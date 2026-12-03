"""The small part of the Minecraft Java protocol the waker needs.

The handshake, the server list (status + ping), the login start, the encryption request/response used to verify a
player with Mojang, and the login disconnect. Every read is bounded in size and time: clients are untrusted, and so
is the server software probed by server_list_ping().
"""
import asyncio
import hashlib
import json
import struct
import uuid as uuidlib
from dataclasses import dataclass

from .config import CLIENT_TIMEOUT, MAX_PACKET

STATE_STATUS = 1
STATE_LOGIN = 2
STATE_TRANSFER = 3

# protocol numbers where the login packets changed shape
PROTOCOL_1_19_3 = 761      # login start: name + optional UUID; encryption response: secret + token
PROTOCOL_1_20_2 = 764      # login start: name + UUID
PROTOCOL_1_20_5 = 766      # encryption request gains "should authenticate"


# ---------------- encoding ----------------
def varint(value: int) -> bytes:
    value &= 0xFFFFFFFF
    out = b""
    while True:
        byte, value = value & 0x7F, value >> 7
        out += bytes([byte | (0x80 if value else 0)])
        if not value:
            return out


def string(text: str) -> bytes:
    data = text.encode("utf-8")
    return varint(len(data)) + data


def packet(packet_id: int, payload: bytes = b"") -> bytes:
    body = varint(packet_id) + payload
    return varint(len(body)) + body


# ---------------- decoding ----------------
def take_varint(buf: bytes, i: int) -> tuple[int, int]:
    value = 0
    for shift in range(0, 35, 7):
        byte = buf[i]
        i += 1
        value |= (byte & 0x7F) << shift
        if not byte & 0x80:
            return value, i
    raise ValueError("varint too long")


def take_string(buf: bytes, i: int, max_chars: int = 255) -> tuple[str, int]:
    length, i = take_varint(buf, i)
    if length > max_chars * 4 or i + length > len(buf):
        raise ValueError("bad string")
    return buf[i:i + length].decode("utf-8", "replace"), i + length


async def read_varint(reader: asyncio.StreamReader) -> int:
    value = 0
    for i in range(5):
        byte = (await reader.readexactly(1))[0]
        value |= (byte & 0x7F) << (7 * i)
        if not byte & 0x80:
            return value
    raise ValueError("varint too long")


async def read_packet(reader: asyncio.StreamReader, max_size: int = MAX_PACKET,
                      timeout: float = CLIENT_TIMEOUT) -> tuple[int, bytes]:
    """(packet id, payload) of the next packet; raises on anything oversized, malformed or slow."""
    length = await asyncio.wait_for(read_varint(reader), timeout)
    if not 0 < length <= max_size:
        raise ValueError("bad packet length")
    data = await asyncio.wait_for(reader.readexactly(length), timeout)
    packet_id, i = take_varint(data, 0)
    return packet_id, data[i:]


# ---------------- what a client sends ----------------
@dataclass(frozen=True)
class Handshake:
    protocol: int
    next_state: int


async def read_handshake(reader: asyncio.StreamReader) -> Handshake | None:
    packet_id, data = await read_packet(reader)
    if packet_id != 0x00:
        return None
    protocol, i = take_varint(data, 0)
    _, i = take_string(data, i)          # server address the client typed
    i += 2                               # port
    next_state, _ = take_varint(data, i)
    return Handshake(protocol, next_state)


@dataclass(frozen=True)
class LoginStart:
    name: str
    uuid: str | None        # what the client claims; only trusted after Mojang verified it


async def read_login_start(reader: asyncio.StreamReader, protocol: int) -> LoginStart:
    packet_id, data = await read_packet(reader)
    if packet_id != 0x00:
        return LoginStart("", None)
    name, i = take_string(data, 0, max_chars=16)
    claimed = None
    try:
        if protocol >= PROTOCOL_1_20_2:
            claimed = str(uuidlib.UUID(bytes=data[i:i + 16]))
        elif protocol >= PROTOCOL_1_19_3 and data[i:i + 1] == b"\x01":
            claimed = str(uuidlib.UUID(bytes=data[i + 1:i + 17]))
    except ValueError:
        claimed = None
    return LoginStart(name, claimed)


def encryption_request(public_key_der: bytes, verify_token: bytes, protocol: int) -> bytes:
    """Asks the client to encrypt the connection; an official client then authenticates with Mojang."""
    payload = string("") + varint(len(public_key_der)) + public_key_der + varint(len(verify_token)) + verify_token
    if protocol >= PROTOCOL_1_20_5:
        payload += b"\x01"                    # should authenticate
    return packet(0x01, payload)


async def read_encryption_response(reader: asyncio.StreamReader) -> tuple[bytes, bytes] | None:
    """(encrypted shared secret, encrypted verify token), or None if the client sent something else."""
    packet_id, data = await read_packet(reader)
    if packet_id != 0x01:
        return None
    secret_len, i = take_varint(data, 0)
    secret = data[i:i + secret_len]
    token_len, j = take_varint(data, i + secret_len)
    token = data[j:j + token_len]
    if len(secret) != secret_len or len(token) != token_len or not 0 < secret_len <= 512 or not 0 < token_len <= 512:
        raise ValueError("bad encryption response")
    return secret, token


def server_hash(server_id: str, shared_secret: bytes, public_key_der: bytes) -> str:
    """Minecraft's session hash: SHA-1 printed as a signed (two's complement) hexadecimal number."""
    digest = hashlib.sha1(server_id.encode("ascii") + shared_secret + public_key_der).digest()
    number = int.from_bytes(digest, "big", signed=True)
    return format(number, "x") if number >= 0 else "-" + format(-number, "x")


# ---------------- what the waker answers ----------------
def status_response(version: str, protocol: int, max_players: int, motd: str) -> bytes:
    status = {
        "version": {"name": version, "protocol": protocol},
        "players": {"max": max_players, "online": 0, "sample": []},
        "description": {"text": motd},
    }
    return packet(0x00, string(json.dumps(status, ensure_ascii=False)))


async def answer_status(reader: asyncio.StreamReader, writer: asyncio.StreamWriter, response: bytes) -> None:
    """Status request -> response, then echo the ping so the client can show a latency."""
    await read_packet(reader)
    writer.write(response)
    await writer.drain()
    try:
        packet_id, payload = await read_packet(reader)
        if packet_id == 0x01 and len(payload) == 8:
            writer.write(packet(0x01, payload))
    except (asyncio.TimeoutError, asyncio.IncompleteReadError, ValueError):
        pass


def disconnect(text: str) -> bytes:
    """Login Disconnect: the message a player sees on the "disconnected" screen."""
    return packet(0x00, string(json.dumps({"text": text}, ensure_ascii=False)))


# ---------------- probing a real server ----------------
@dataclass(frozen=True)
class ServerStatus:
    version: str | None
    protocol: int | None
    max_players: int


async def server_list_ping(host: str, port: int, timeout: float = 3.0) -> ServerStatus | None:
    """Status of a running server, or None if it does not answer (yet)."""
    try:
        reader, writer = await asyncio.wait_for(asyncio.open_connection(host, port), timeout)
    except (OSError, asyncio.TimeoutError):
        return None
    try:
        handshake = varint(0x00) + varint(767) + string(host) + struct.pack(">H", port) + varint(STATE_STATUS)
        writer.write(varint(len(handshake)) + handshake + packet(0x00))
        await writer.drain()
        _, data = await read_packet(reader, max_size=1 << 20, timeout=timeout)   # favicons make this a few KB
        status = json.loads(take_string(data, 0, max_chars=1 << 18)[0])
        version, players = status.get("version") or {}, status.get("players") or {}
        return ServerStatus(version.get("name"), version.get("protocol"), int(players.get("max", 20)))
    except Exception:
        return None
    finally:
        writer.close()
