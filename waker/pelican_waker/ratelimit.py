"""Per-IP connection limit, so a flood of connections cannot become a flood of wake requests to the panel."""
import time


class RateLimiter:
    def __init__(self, limit: int, window: float, max_tracked: int = 10000):
        self.limit, self.window, self.max_tracked = limit, window, max_tracked
        self._hits: dict[str, list[float]] = {}

    def admit(self, key: str) -> bool:
        now = time.monotonic()
        hits = [t for t in self._hits.get(key, ()) if now - t < self.window]
        allowed = len(hits) < self.limit
        if allowed:
            hits.append(now)
        self._hits[key] = hits
        if len(self._hits) > self.max_tracked:      # keeps memory bounded under a spoofed-source flood
            self._hits.clear()
        return allowed
