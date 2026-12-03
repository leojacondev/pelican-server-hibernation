"""End to end: a fake Minecraft client joins a sleeping server through the Sleeper, verified by a fake Mojang."""
import asyncio
import http.server
import json
import threading
import unittest
import urllib.parse
import uuid
from unittest import mock

from cryptography.hazmat.primitives import serialization
from cryptography.hazmat.primitives.asymmetric import padding
from cryptography.hazmat.primitives.ciphers import Cipher, algorithms, modes

from pelican_waker import minecraft
from pelican_waker.auth import Authenticator
from pelican_waker.panel import Panel
from pelican_waker.ratelimit import RateLimiter
from pelican_waker.sleeper import Shared, Sleeper

SERVER = "3f2a9c1e-5b7d-4e8f-a1b2-c3d4e5f60718"
STEVE = uuid.UUID("8667ba71-b85a-4004-af54-457a9734eed7")
PROTOCOL = 777


class FakeMojang:
    """hasJoined answers 200 only for a session a client registered (what an official client does), else 204."""

    def __init__(self):
        self.sessions: dict[tuple[str, str], dict] = {}
        mojang = self

        class Handler(http.server.BaseHTTPRequestHandler):
            def do_GET(self):
                q = urllib.parse.parse_qs(urllib.parse.urlparse(self.path).query)
                profile = mojang.sessions.get((q.get("username", [""])[0], q.get("serverId", [""])[0]))
                body = json.dumps(profile).encode() if profile else b""
                self.send_response(200 if profile else 204)
                self.end_headers()
                self.wfile.write(body)

            def log_message(self, *args):
                pass

        self.httpd = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.url = f"http://127.0.0.1:{self.httpd.server_address[1]}"
        threading.Thread(target=self.httpd.serve_forever, daemon=True).start()


async def client_join(port: int, name: str, mojang: FakeMojang | None, official: bool) -> str:
    """A client joining: handshake, login start, then (if asked) encryption; returns the disconnect text it sees."""
    reader, writer = await asyncio.open_connection("127.0.0.1", port)
    hs = minecraft.varint(PROTOCOL) + minecraft.string("127.0.0.1") + port.to_bytes(2, "big") + minecraft.varint(2)
    writer.write(minecraft.packet(0x00, hs) + minecraft.packet(0x00, minecraft.string(name) + STEVE.bytes))
    await writer.drain()
    packet_id, data = await minecraft.read_packet(reader, max_size=1 << 16)
    decrypt = None
    if packet_id == 0x01:                                       # encryption request
        _, i = minecraft.take_string(data, 0)
        key_len, i = minecraft.take_varint(data, i)
        der = data[i:i + key_len]
        tok_len, j = minecraft.take_varint(data, i + key_len)
        token = data[j:j + tok_len]
        public_key = serialization.load_der_public_key(der)
        secret = bytes(range(16))
        if official and mojang is not None:                     # what the official client does with Mojang
            mojang.sessions[(name, minecraft.server_hash("", secret, der))] = {"id": STEVE.hex, "name": name}
        enc = lambda b: public_key.encrypt(b, padding.PKCS1v15())
        writer.write(minecraft.packet(0x01, minecraft.varint(128) + enc(secret) + minecraft.varint(128) + enc(token)))
        await writer.drain()
        decrypt = Cipher(algorithms.AES(secret), modes.CFB8(secret)).decryptor().update
        raw = await asyncio.wait_for(reader.read(4096), 5)
        raw = decrypt(raw)
        length, i = minecraft.take_varint(raw, 0)
        packet_id, i = minecraft.take_varint(raw, i)
        data = raw[i:]
    writer.close()
    assert packet_id == 0x00, packet_id                         # login disconnect
    return json.loads(minecraft.take_string(data, 0, max_chars=1 << 12)[0])["text"]


class AuthenticatedWakeTest(unittest.IsolatedAsyncioTestCase):
    async def asyncSetUp(self):
        self.mojang = FakeMojang()
        self.panel = mock.AsyncMock(spec=Panel)
        self.panel.wake.return_value = "starting"
        shared = Shared(self.panel, 10000, 10, RateLimiter(100, 10), Authenticator(session_server=self.mojang.url))
        shared.messages = {"kick_starting": "Starting", "kick_not_allowed": "Not allowed"}
        self.sleeper = Sleeper(SERVER, {}, shared)
        self.sleeper.update({"name": "Survival", "ip": "127.0.0.1", "port": 25565, "state": "offline", "online_mode": True})
        self.server = await asyncio.start_server(self.sleeper.handle, "127.0.0.1", 0)
        self.port = self.server.sockets[0].getsockname()[1]

    async def asyncTearDown(self):
        self.server.close()
        await self.server.wait_closed()
        self.mojang.httpd.shutdown()

    async def test_official_account_wakes_it_with_its_verified_uuid(self):
        self.assertEqual(await client_join(self.port, "Steve", self.mojang, official=True), "Starting")
        self.panel.wake.assert_awaited_once_with(SERVER, "Steve", "127.0.0.1", str(STEVE), True)

    async def test_cracked_client_cannot_wake_it(self):
        self.assertEqual(await client_join(self.port, "Steve", self.mojang, official=False), "Not allowed")
        self.panel.wake.assert_not_awaited()

    async def test_offline_mode_server_takes_the_name_unverified(self):
        self.sleeper.online_mode = False
        self.assertEqual(await client_join(self.port, "Steve", None, official=False), "Starting")
        self.panel.wake.assert_awaited_once_with(SERVER, "Steve", "127.0.0.1", None, False)

    async def test_another_game_version_still_wakes_it(self):
        # the server may accept it (ViaVersion); only the server can tell
        self.sleeper.memo.update(version="26.1", protocol=770)
        self.assertEqual(await client_join(self.port, "Steve", self.mojang, official=True), "Starting")
        self.panel.wake.assert_awaited_once()


class LoginPacketsTest(unittest.IsolatedAsyncioTestCase):
    async def test_login_start_with_uuid(self):
        reader = asyncio.StreamReader()
        reader.feed_data(minecraft.packet(0x00, minecraft.string("Steve") + STEVE.bytes))
        login = await minecraft.read_login_start(reader, PROTOCOL)
        self.assertEqual(login, minecraft.LoginStart("Steve", str(STEVE)))

    def test_encryption_request_asks_to_authenticate_on_new_clients(self):
        self.assertTrue(minecraft.encryption_request(b"k", b"t", 777).endswith(b"\x01"))
        self.assertFalse(minecraft.encryption_request(b"k", b"t", 763).endswith(b"\x01"))

    def test_session_hash_reference_values(self):
        # reference values of the Minecraft protocol documentation
        self.assertEqual(minecraft.server_hash("Notch", b"", b""), "4ed1f46bbe04bc756bcb17c0c7ce3e4632f06a48")
        self.assertEqual(minecraft.server_hash("jeb_", b"", b""), "-7c9d5b0044c130109a5d7b5fb5c317c02b4e28c1")
        self.assertEqual(minecraft.server_hash("simon", b"", b""), "88e16a1019277b15d58faf0541e11910eb756f6")


if __name__ == "__main__":
    unittest.main()
