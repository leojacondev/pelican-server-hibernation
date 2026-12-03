import asyncio
import time
import unittest
from unittest import mock

from pelican_waker.nat import Redirect
from pelican_waker.panel import Panel
from pelican_waker.ratelimit import RateLimiter
from pelican_waker.sleeper import Shared, Sleeper

UUID = "3f2a9c1e-5b7d-4e8f-a1b2-c3d4e5f60718"


class RedirectTest(unittest.TestCase):
    def test_rule_for_an_address(self):
        rule = Redirect("203.0.113.10", 25565, 35565, UUID).rule
        self.assertEqual(rule[:7], ["PREROUTING", "-p", "tcp", "-d", "203.0.113.10/32", "--dport", "25565"])
        self.assertEqual(rule[-2:], ["--to-ports", "35565"])
        self.assertIn(f"pelican-hibernation {UUID}", rule)

    def test_any_address_has_no_destination(self):
        self.assertNotIn("-d", Redirect("0.0.0.0", 25565, 35565, UUID).rule)


class RateLimiterTest(unittest.TestCase):
    def test_burst_then_refuse(self):
        limiter = RateLimiter(limit=3, window=60)
        self.assertEqual([limiter.admit("1.2.3.4") for _ in range(4)], [True, True, True, False])
        self.assertTrue(limiter.admit("5.6.7.8"))

    def test_memory_stays_bounded(self):
        limiter = RateLimiter(limit=1, window=60, max_tracked=100)
        for i in range(1000):
            limiter.admit(f"10.0.{i // 256}.{i % 256}")
        self.assertLessEqual(len(limiter._hits), 100)


class SleeperTest(unittest.IsolatedAsyncioTestCase):
    def sleeper(self, wake_result="starting"):
        panel = mock.AsyncMock(spec=Panel)
        panel.wake.return_value = wake_result
        shared = Shared(panel, 10000, 10, RateLimiter(100, 10))
        shared.messages = {"kick_starting": "Join again in :seconds s", "kick_not_allowed": "Not allowed"}
        s = Sleeper(UUID, {}, shared)
        s.update({"name": "Survival", "ip": "203.0.113.10", "port": 25565, "state": "offline", "online_mode": False})
        return s, panel

    async def test_allowed_player_wakes_it(self):
        s, panel = self.sleeper("starting")
        self.assertEqual(await s._join("Steve", "1.2.3.4"), "Join again in 35 s")
        panel.wake.assert_awaited_once_with(UUID, "Steve", "1.2.3.4", None, False)
        self.assertTrue(s.starting())

    async def test_while_starting_the_panel_is_not_asked_again(self):
        s, panel = self.sleeper("starting")
        await s._join("Steve", "1.2.3.4")
        await s._join("Alex", "1.2.3.5")
        panel.wake.assert_awaited_once()

    async def test_denied_player(self):
        s, _ = self.sleeper("denied")
        self.assertEqual(await s._join("Stranger", "1.2.3.4"), "Not allowed")
        self.assertFalse(s.starting())

    async def test_invalid_name_never_reaches_the_panel(self):
        s, panel = self.sleeper()
        for name in ("", "a b", "x" * 17, "name;rm", "ção"):
            self.assertEqual(await s._join(name, "1.2.3.4"), "Not allowed")
        panel.wake.assert_not_awaited()

    async def test_panel_down_is_reported_politely(self):
        s, panel = self.sleeper()
        panel.wake.side_effect = OSError("connection refused")
        self.assertIn("could not be started", await s._join("Steve", "1.2.3.4"))

    def test_bad_addresses_from_the_panel_are_refused(self):
        s, _ = self.sleeper()
        for info in ({"ip": "1.2.3.4; rm -rf /", "port": 25565}, {"ip": "1.2.3.4", "port": 70000},
                     {"ip": "1.2.3.4", "port": 0}):
            with self.assertRaises(ValueError):
                s.update({"name": "x", "state": "offline", **info})

    def test_online_mode_defaults_to_true(self):
        s, _ = self.sleeper()
        s.update({"name": "x", "ip": "203.0.113.10", "port": 25565, "state": "offline"})
        self.assertTrue(s.online_mode)

    async def test_server_stopped_by_hand_is_left_alone(self):
        s, _ = self.sleeper()
        s.update({"name": "x", "ip": "203.0.113.10", "port": 25565, "state": "offline", "asleep": False})
        with mock.patch.object(s, "hold", mock.AsyncMock()) as hold:
            await s.tick()
        hold.assert_not_awaited()

    async def test_asleep_server_is_held(self):
        s, _ = self.sleeper()
        s.update({"name": "x", "ip": "203.0.113.10", "port": 25565, "state": "offline", "asleep": True})
        with mock.patch.object(s, "hold", mock.AsyncMock()) as hold:
            await s.tick()
        hold.assert_awaited_once()

    async def test_held_port_is_released_when_stopped_by_hand(self):
        s, _ = self.sleeper()
        s.redirect = mock.Mock()
        s.update({"name": "x", "ip": "203.0.113.10", "port": 25565, "state": "offline", "asleep": False})
        with mock.patch.object(s, "release", mock.AsyncMock()) as release:
            await s.tick()
        release.assert_awaited_once()

    def test_old_panels_without_the_flag_count_as_asleep(self):
        s, _ = self.sleeper()
        s.update({"name": "x", "ip": "203.0.113.10", "port": 25565, "state": "offline"})
        self.assertTrue(s.asleep)

    def test_server_list_always_looks_compatible(self):
        s, _ = self.sleeper()
        s.memo.update(version="26.3", protocol=777)
        status = s._status(770)                      # an older client, e.g. on a ViaVersion server
        self.assertIn(b'"protocol": 770', status)
        self.assertIn(b'"name": "26.3"', status)


if __name__ == "__main__":
    unittest.main()
