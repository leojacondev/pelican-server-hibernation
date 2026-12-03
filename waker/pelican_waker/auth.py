"""Verifies a joining player with Mojang, the same way an online-mode Minecraft server does.

The waker asks the client to encrypt the connection; an official client then reports the session to Mojang, and the
waker asks Mojang's session server whether that player really joined. A cracked client cannot pass this, and nobody
can borrow another player's name. The answer gives the player's real name and UUID.

After the handshake the connection is encrypted (AES/CFB8, key = IV = shared secret), so the final disconnect message
has to be encrypted too: verify() returns the encrypt function along with the result.
"""
import asyncio
import json
import os
import urllib.error
import urllib.parse
import urllib.request
import uuid as uuidlib
from dataclasses import dataclass
from typing import Callable

from cryptography.hazmat.primitives import serialization
from cryptography.hazmat.primitives.asymmetric import padding, rsa
from cryptography.hazmat.primitives.ciphers import Cipher, algorithms, modes

from . import minecraft

SESSION_SERVER = os.environ.get("SESSION_SERVER", "https://sessionserver.mojang.com").rstrip("/")


@dataclass(frozen=True)
class Verified:
    name: str
    uuid: str


Encrypt = Callable[[bytes], bytes]


class Authenticator:
    def __init__(self, session_server: str = SESSION_SERVER):
        # one key pair per process, like a Minecraft server (1024-bit RSA is what the protocol uses)
        self._key = rsa.generate_private_key(public_exponent=65537, key_size=1024)
        self.public_der = self._key.public_key().public_bytes(
            serialization.Encoding.DER, serialization.PublicFormat.SubjectPublicKeyInfo)
        self.session_server = session_server.rstrip("/")

    def _decrypt(self, data: bytes) -> bytes:
        return self._key.decrypt(data, padding.PKCS1v15())

    def _has_joined(self, name: str, server_hash: str) -> dict | None:
        query = urllib.parse.urlencode({"username": name, "serverId": server_hash})
        request = urllib.request.Request(f"{self.session_server}/session/minecraft/hasJoined?{query}",
                                         headers={"User-Agent": "pelican-hibernation-waker", "Accept": "application/json"})
        with urllib.request.urlopen(request, timeout=10) as response:
            if response.status != 200:
                return None                       # 204: Mojang does not know this session
            body = response.read(64 * 1024)
        data = json.loads(body or b"null")
        return data if isinstance(data, dict) else None

    async def verify(self, reader: asyncio.StreamReader, writer: asyncio.StreamWriter, login: minecraft.LoginStart,
                     protocol: int) -> tuple[Verified | None, Encrypt | None]:
        """(the verified player or None, the encrypt function once the client switched to encryption, else None).

        None as the player means: not an official account, a wrong session, or Mojang unreachable. Whatever is sent
        to the client after a non-None encrypt function must go through it."""
        token = os.urandom(4)
        writer.write(minecraft.encryption_request(self.public_der, token, protocol))
        await writer.drain()
        answer = await minecraft.read_encryption_response(reader)
        if answer is None:
            return None, None
        try:
            secret = self._decrypt(answer[0])
            if self._decrypt(answer[1]) != token or len(secret) != 16:
                return None, None
        except ValueError:
            return None, None

        # from here on the client encrypts and expects encrypted data
        encrypt = Cipher(algorithms.AES(secret), modes.CFB8(secret)).encryptor().update
        session = minecraft.server_hash("", secret, self.public_der)
        try:
            profile = await asyncio.to_thread(self._has_joined, login.name, session)
        except (OSError, urllib.error.URLError, ValueError):
            profile = None
        if not profile or not profile.get("id") or not profile.get("name"):
            return None, encrypt
        try:
            player_uuid = str(uuidlib.UUID(hex=str(profile["id"])))
        except ValueError:
            return None, encrypt
        return Verified(name=str(profile["name"])[:16], uuid=player_uuid), encrypt
