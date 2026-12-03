import asyncio
import json
import unittest

from pelican_waker import minecraft


def reader_with(data: bytes) -> asyncio.StreamReader:
    reader = asyncio.StreamReader()
    reader.feed_data(data)
    reader.feed_eof()
    return reader


class VarintTest(unittest.TestCase):
    def test_round_trip(self):
        for value in (0, 1, 127, 128, 255, 25565, 2097151, 2147483647):
            self.assertEqual(minecraft.take_varint(minecraft.varint(value), 0), (value, len(minecraft.varint(value))))

    def test_negative_is_encoded_as_unsigned_32_bit(self):
        self.assertEqual(minecraft.varint(-1), b"\xff\xff\xff\xff\x0f")

    def test_too_long_is_rejected(self):
        with self.assertRaises(ValueError):
            minecraft.take_varint(b"\xff\xff\xff\xff\xff\xff", 0)

    def test_string_bounds(self):
        data = minecraft.string("Steve")
        self.assertEqual(minecraft.take_string(data, 0), ("Steve", len(data)))
        with self.assertRaises(ValueError):
            minecraft.take_string(minecraft.string("x" * 20), 0, max_chars=4)
        with self.assertRaises(ValueError):                       # declared longer than the buffer
            minecraft.take_string(minecraft.varint(50) + b"abc", 0)


class ReadingClientsTest(unittest.IsolatedAsyncioTestCase):
    def handshake(self, next_state: int) -> bytes:
        body = minecraft.varint(777) + minecraft.string("play.example.com") + (25565).to_bytes(2, "big") + minecraft.varint(next_state)
        return minecraft.packet(0x00, body)

    async def test_handshake_and_login_name(self):
        reader = reader_with(self.handshake(2) + minecraft.packet(0x00, minecraft.string("Notch") + bytes(16)))
        handshake = await minecraft.read_handshake(reader)
        self.assertEqual(handshake, minecraft.Handshake(protocol=777, next_state=2))
        login = await minecraft.read_login_start(reader, handshake.protocol)
        self.assertEqual(login.name, "Notch")

    async def test_oversized_packet_is_refused(self):
        with self.assertRaises(ValueError):
            await minecraft.read_packet(reader_with(minecraft.varint(1 << 20) + b"x"))

    async def test_empty_packet_is_refused(self):
        with self.assertRaises(ValueError):
            await minecraft.read_packet(reader_with(minecraft.varint(0)))

    async def test_slow_client_times_out(self):
        reader = asyncio.StreamReader()           # never fed
        with self.assertRaises(asyncio.TimeoutError):
            await minecraft.read_packet(reader, timeout=0.05)


class AnswersTest(unittest.TestCase):
    def decode(self, data: bytes) -> tuple[int, dict]:
        length, i = minecraft.take_varint(data, 0)
        packet_id, j = minecraft.take_varint(data, i)
        return packet_id, json.loads(minecraft.take_string(data, j, max_chars=1 << 16)[0])

    def test_status_response(self):
        packet_id, status = self.decode(minecraft.status_response("26.3", 777, 20, "§7Sleeping"))
        self.assertEqual(packet_id, 0x00)
        self.assertEqual(status["version"], {"name": "26.3", "protocol": 777})
        self.assertEqual(status["players"]["online"], 0)
        self.assertEqual(status["description"]["text"], "§7Sleeping")

    def test_disconnect(self):
        self.assertEqual(self.decode(minecraft.disconnect("Wait a bit")), (0x00, {"text": "Wait a bit"}))


class ServerListPingTest(unittest.IsolatedAsyncioTestCase):
    async def serve(self, reply: bytes):
        async def handler(reader, writer):
            await minecraft.read_packet(reader)            # handshake
            await minecraft.read_packet(reader)            # status request
            writer.write(reply)
            await writer.drain()
            writer.close()
        server = await asyncio.start_server(handler, "127.0.0.1", 0)
        return server, server.sockets[0].getsockname()[1]

    async def test_reads_a_real_status(self):
        server, port = await self.serve(minecraft.status_response("26.3", 777, 30, "hi"))
        async with server:
            status = await minecraft.server_list_ping("127.0.0.1", port, timeout=2)
        self.assertEqual(status, minecraft.ServerStatus("26.3", 777, 30))

    async def test_lying_length_is_survived(self):
        server, port = await self.serve(minecraft.varint(2147483647) + b"x")   # claims 2 GB
        async with server:
            self.assertIsNone(await minecraft.server_list_ping("127.0.0.1", port, timeout=1))

    async def test_nothing_listening(self):
        server = await asyncio.start_server(lambda r, w: None, "127.0.0.1", 0)
        port = server.sockets[0].getsockname()[1]
        server.close()
        await server.wait_closed()
        self.assertIsNone(await minecraft.server_list_ping("127.0.0.1", port, timeout=1))


if __name__ == "__main__":
    unittest.main()
