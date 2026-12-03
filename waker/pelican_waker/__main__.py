"""Entry point: python -m pelican_waker

While a Minecraft Java server with hibernation on is offline, its game port is redirected (NAT) to the waker, which
shows the panel's "sleeping" MOTD and asks the panel to start the server when a player who could join tries to. The port is
never bound, so starting from the panel always works; the redirect goes away as soon as the server answers.
See README.md for the environment variables.
"""
import asyncio
import logging
import signal
import socket
import urllib.error

from . import __version__, nat, state
from .config import MAX_CLIENTS, PER_IP_LIMIT, PER_IP_WINDOW, UUID_RE, Config
from .panel import Panel
from .ratelimit import RateLimiter
from .sleeper import Shared, Sleeper

log = logging.getLogger("waker")


async def sync_servers(shared: Shared, sleepers: dict[str, Sleeper], memory: dict) -> None:
    """Brings the set of sleepers in line with the servers the panel lists for this node."""
    data = await shared.panel.servers()
    shared.messages = {k: str(v) for k, v in (data.get("messages") or {}).items()}
    seen = set()
    for info in data.get("servers") or []:
        uuid = str(info.get("uuid", ""))
        if not UUID_RE.fullmatch(uuid) or not info.get("port"):
            continue
        sleeper = sleepers.get(uuid) or Sleeper(uuid, memory, shared)
        try:
            sleeper.update(info)
        except (ValueError, TypeError, KeyError) as e:
            log.warning("ignoring %s: %s", uuid[:8], e)
            continue
        if uuid not in sleepers:
            sleepers[uuid] = sleeper
            log.info("hibernation on: %s", sleeper)
        seen.add(uuid)
    for uuid in list(sleepers):
        if uuid not in seen:
            await sleepers[uuid].release()
            log.info("hibernation off: %s", sleepers.pop(uuid))


async def run(config: Config) -> None:
    config.validate()
    if config.panel_url.startswith("http://"):
        log.warning("PANEL_URL is not https: the token travels in clear text")

    shared = Shared(Panel(config.panel_url, config.token), config.port_offset, MAX_CLIENTS,
                    RateLimiter(PER_IP_LIMIT, PER_IP_WINDOW))
    memory = state.load(config.state_file)
    sleepers: dict[str, Sleeper] = {}
    nat.remove_all()                                   # rules left behind by a crash

    stop = asyncio.Event()
    loop = asyncio.get_running_loop()
    for sig in (signal.SIGTERM, signal.SIGINT):
        loop.add_signal_handler(sig, stop.set)
    log.info("pelican-hibernation-waker %s, panel %s", __version__, config.panel_url)

    while not stop.is_set():
        try:
            await sync_servers(shared, sleepers, memory)
        except urllib.error.HTTPError as e:
            log.error("panel answered HTTP %s%s", e.code, " (token revoked or wrong?)" if e.code == 401 else "")
        except Exception as e:
            log.warning("panel unreachable: %s", e)

        for sleeper in list(sleepers.values()):
            try:
                await sleeper.tick()
            except Exception as e:
                log.warning("%s: %s", sleeper, e)
        state.save(config.state_file, memory)
        try:
            await asyncio.wait_for(stop.wait(), config.poll_seconds)
        except asyncio.TimeoutError:
            pass

    for sleeper in sleepers.values():
        await sleeper.release()
    nat.remove_all()
    log.info("stopped; all redirects removed")


def main() -> None:
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s", datefmt="%Y-%m-%d %H:%M:%S")
    socket.setdefaulttimeout(15)
    asyncio.run(run(Config.from_env()))


if __name__ == "__main__":
    main()
