"""Configuration from the environment, and the limits applied to clients."""
import os
import re
from dataclasses import dataclass

TAG = "pelican-hibernation"                      # iptables comment prefix of every rule the waker owns
UUID_RE = re.compile(r"[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}")
PLAYER_RE = re.compile(r"[A-Za-z0-9_]{1,16}")    # a valid Minecraft Java name

MAX_PACKET = 2048          # handshake and login start are tiny; anything bigger is dropped
CLIENT_TIMEOUT = 5         # seconds a client gets to send each packet
MAX_CLIENTS = 256          # connections handled at once
PER_IP_LIMIT = 20          # connections per IP ...
PER_IP_WINDOW = 10.0       # ... per this many seconds


@dataclass(frozen=True)
class Config:
    panel_url: str
    token: str
    port_offset: int = 10000
    poll_seconds: int = 5
    state_file: str = "/data/state.json"

    @classmethod
    def from_env(cls) -> "Config":
        return cls(
            panel_url=os.environ.get("PANEL_URL", "").rstrip("/"),
            token=os.environ.get("WAKER_TOKEN", ""),
            port_offset=int(os.environ.get("PORT_OFFSET", "10000")),
            poll_seconds=max(2, int(os.environ.get("POLL_SECONDS", "5"))),
            state_file=os.path.join(os.environ.get("STATE_DIR", "/data"), "state.json"),
        )

    def validate(self) -> None:
        if not self.panel_url.startswith(("https://", "http://")) or not self.token:
            raise SystemExit("PANEL_URL and WAKER_TOKEN are required")
        if not 1 <= self.port_offset <= 60000:
            raise SystemExit("PORT_OFFSET must be between 1 and 60000")
