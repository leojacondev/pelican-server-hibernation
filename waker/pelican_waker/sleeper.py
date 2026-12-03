"""One server with hibernation on: holds its port while it sleeps, wakes it, and hands the port back.

A player wakes the server only if they could join it: an official account when the server is in online mode
(verified with Mojang, see auth.py), and not refused by the panel (bans, IP bans, whitelist). The game version is not
checked: with ViaVersion and similar plugins a server accepts many versions, and only the server itself knows which.
"""
import asyncio
import ipaddress
import logging
import time
import urllib.error

from . import minecraft
from .auth import Authenticator
from .config import PLAYER_RE
from .nat import Redirect
from .panel import Panel
from .ratelimit import RateLimiter

log = logging.getLogger("waker")

WAKE_GRACE = 300          # seconds a woken server gets to come up before it counts as asleep again
FALLBACK = {
    "motd_sleeping": "Server sleeping\nJoin to wake it up",
    "motd_starting": "Server starting...",
    "kick_starting": "The server is starting.\n\nJoin again in about :seconds seconds.",
    "kick_not_allowed": "You cannot join this server.",
}
UNAVAILABLE = "The server could not be started right now. Try again in a moment."


class Shared:
    """What every sleeper of the node shares: the panel, the messages, and the limits on clients."""

    def __init__(self, panel: Panel, port_offset: int, max_clients: int, limiter: RateLimiter,
                 authenticator: Authenticator | None = None):
        self.panel = panel
        self._authenticator = authenticator
        self.port_offset = port_offset
        self.messages: dict[str, str] = {}
        self.clients = asyncio.Semaphore(max_clients)
        self.limiter = limiter

    def message(self, key: str) -> str:
        return str(self.messages.get(key) or FALLBACK[key])

    @property
    def authenticator(self) -> Authenticator:
        if self._authenticator is None:           # created on first use: generating the RSA key takes a moment
            self._authenticator = Authenticator()
        return self._authenticator


class Sleeper:
    def __init__(self, uuid: str, memory: dict, shared: Shared):
        self.uuid = uuid
        self.shared = shared
        self.memo = memory.setdefault(uuid, {"version": None, "protocol": None, "max": 20, "start_seconds": 30})
        self.name, self.ip, self.port, self.state = uuid[:8], None, 0, "unknown"
        self.online_mode = True                   # until the panel says otherwise: the safe assumption
        self.asleep = True
        self.listener: asyncio.Server | None = None
        self.redirect: Redirect | None = None
        self.waking_until = 0.0
        self.woke_at = 0.0

    def __repr__(self) -> str:
        return f"{self.name} ({self.uuid[:8]})"

    # ---- what the panel says about the server ----
    def update(self, info: dict) -> None:
        """Applies the panel's view of the server; raises ValueError on an address or port that makes no sense."""
        ip, port = str(info.get("ip") or ""), int(info["port"])
        ipaddress.ip_address(ip)
        if not 1 <= port <= 65535 - self.shared.port_offset:
            raise ValueError(f"port {port} out of range")
        self.name, self.state = str(info.get("name", ""))[:64] or self.uuid[:8], str(info.get("state", ""))
        self.online_mode = info.get("online_mode") is not False
        # asleep: put to sleep by the plugin. A server stopped by hand (or crashed) is not asleep and is left alone.
        # Panels older than 0.2.2 do not send it: keep the old behaviour (every offline server counts as asleep).
        self.asleep = info.get("asleep") is not False
        if (ip, port) != (self.ip, self.port):
            self._drop_redirect()
        self.ip, self.port = ip, port

    @property
    def probe_host(self) -> str:
        return self.ip if self.ip and self.ip not in ("0.0.0.0", "::") else "127.0.0.1"

    def starting(self) -> bool:
        return self.state != "offline" or time.time() < self.waking_until

    # ---- holding and handing back the port ----
    async def hold(self) -> None:
        target = self.port + self.shared.port_offset
        if not self.listener:
            try:
                self.listener = await asyncio.start_server(self.handle, None, target, reuse_address=True)
            except OSError as e:
                log.warning("%s: cannot listen on %d (%s)", self, target, e)
                return
        if not self.redirect:
            redirect = Redirect(self.ip, self.port, target, self.uuid)
            error = redirect.add()
            if error:
                log.warning("%s: %s", self, error)
                return
            self.redirect = redirect
            log.info("%s sleeping; %s:%s redirected to the waker", self, self.ip, self.port)

    def _drop_redirect(self) -> None:
        if self.redirect:
            self.redirect.remove()
            self.redirect = None

    async def release(self) -> None:
        self._drop_redirect()
        if self.listener:
            self.listener.close()
            self.listener = None

    # ---- clients knocking on the sleeping port ----
    async def handle(self, reader: asyncio.StreamReader, writer: asyncio.StreamWriter) -> None:
        peer = str((writer.get_extra_info("peername") or ("",))[0])
        if not self.shared.limiter.admit(peer):
            writer.close()
            return
        async with self.shared.clients:
            try:
                handshake = await minecraft.read_handshake(reader)
                if handshake is None:
                    return
                if handshake.next_state == minecraft.STATE_STATUS:
                    await minecraft.answer_status(reader, writer, self._status(handshake.protocol))
                elif handshake.next_state in (minecraft.STATE_LOGIN, minecraft.STATE_TRANSFER):
                    message, encrypt = await self._login(handshake.protocol, reader, writer, peer)
                    data = minecraft.disconnect(message)
                    writer.write(encrypt(data) if encrypt else data)
                await writer.drain()
            except (asyncio.TimeoutError, asyncio.IncompleteReadError, ValueError, IndexError, ConnectionError):
                pass
            finally:
                writer.close()

    def _status(self, client_protocol: int) -> bytes:
        return minecraft.status_response(
            version=self.memo.get("version") or "Minecraft",
            protocol=client_protocol,      # always "compatible": the server may accept many versions (ViaVersion)
            max_players=int(self.memo.get("max") or 20),
            motd=self.shared.message("motd_starting" if self.starting() else "motd_sleeping"),
        )

    def _starting_message(self) -> str:
        seconds = int(self.memo.get("start_seconds") or 30) + 5
        return self.shared.message("kick_starting").replace(":seconds", str(seconds))

    async def _login(self, protocol: int, reader, writer, peer: str):
        """(message for the player, encrypt function or None); in online mode the account is verified first."""
        if self.starting():
            return self._starting_message(), None
        login = await minecraft.read_login_start(reader, protocol)
        if not PLAYER_RE.fullmatch(login.name or ""):
            return self.shared.message("kick_not_allowed"), None
        if not self.online_mode:                  # offline-mode server: names are not verified by Minecraft either
            return await self._join(login.name, peer), None
        verified, encrypt = await self.shared.authenticator.verify(reader, writer, login, protocol)
        if verified is None:
            log.info("%s: %s (%s) is not a verified account", self, login.name, peer)
            return self.shared.message("kick_not_allowed"), encrypt
        return await self._join(verified.name, peer, verified.uuid, True), encrypt

    async def _join(self, player: str, peer: str, player_uuid: str | None = None, verified: bool = False) -> str:
        """Decides what a joining player is told, waking the server when the panel allows it."""
        if self.starting():
            return self._starting_message()
        if not PLAYER_RE.fullmatch(player or ""):
            return self.shared.message("kick_not_allowed")
        try:
            result = await self.shared.panel.wake(self.uuid, player, peer or None, player_uuid, verified)
        except urllib.error.HTTPError as e:
            log.warning("%s: wake refused by the panel (HTTP %s)", self, e.code)
            return UNAVAILABLE
        except Exception as e:
            log.warning("%s: panel unreachable (%s)", self, e)
            return UNAVAILABLE
        if result == "denied":
            log.info("%s: %s (%s) may not join, so may not wake it", self, player, peer)
            return self.shared.message("kick_not_allowed")
        if result == "starting":
            if not self.woke_at:
                log.info("%s: woken by %s (%s)", self, player, peer)
                self.woke_at = time.time()
            self.waking_until = time.time() + WAKE_GRACE
        return self._starting_message()

    # ---- every poll ----
    async def tick(self) -> None:
        if self.state == "offline" and not self.starting():
            if self.asleep:
                await self.hold()
            elif self.redirect:                       # stopped by hand: hand the port back and stay out of the way
                await self.release()
                log.info("%s was stopped by hand; not answering its port", self)
            return
        if not self.redirect:
            return
        # Starting or running: keep answering ("starting") until the game itself answers, then hand the port back.
        # From the host the probe leaves through OUTPUT, so it reaches the server and not the redirect.
        status = await minecraft.server_list_ping(self.probe_host, self.port)
        if status is None:
            if self.state == "offline" and time.time() >= self.waking_until:
                self.woke_at = 0.0                     # the start never happened: back to sleeping
            return
        self.memo.update(version=status.version, protocol=status.protocol, max=status.max_players)
        if self.woke_at:
            self.memo["start_seconds"] = max(5, min(300, int(time.time() - self.woke_at)))
        self.woke_at = self.waking_until = 0.0
        await self.release()
        log.info("%s is up; port handed back", self)
