# pelican-hibernation-waker

The node half of the **Server Hibernation** plugin for Pelican Panel. The plugin stops servers that have been empty
for a while; the waker starts them again when a player tries to join.

## What it does

While a Minecraft Java server with hibernation on is **offline**:

1. A NAT rule redirects the server's game port to the waker (port + `PORT_OFFSET`, 10000 by default). The game port
   itself is never bound, so starting the server from the panel always works.
2. The game's server list shows the "sleeping" MOTD set in the panel.
3. A player who tries to join is verified with Mojang when the server is in online mode, and then checked by the
   **panel** with the server's own login rules: bans, IP bans, whitelist (the waker never sees the
   list). If allowed, the panel starts the server and the player is asked to join again in a few seconds; the server
   list shows the "starting" MOTD meanwhile.
4. As soon as the server answers on its port, the rule is removed.

## Install

In the panel: **Admin → Hibernation → Wakers → Deploy** on the node. It shows a one-time command like:

```
sudo install -d -m 700 /etc/pelican-hibernation-waker
printf 'PANEL_URL=%s\nWAKER_TOKEN=%s\n' 'https://panel.example.com' 'phw_1.xxxxxxxx' | sudo tee /etc/pelican-hibernation-waker/env >/dev/null
sudo chmod 600 /etc/pelican-hibernation-waker/env
sudo docker run -d --name pelican-hibernation-waker --restart unless-stopped \
  --network host --cap-drop ALL --cap-add NET_ADMIN \
  --security-opt no-new-privileges --read-only --tmpfs /run --tmpfs /tmp \
  --env-file /etc/pelican-hibernation-waker/env \
  -v pelican-hibernation-waker:/data \
  ghcr.io/leojacondev/pelican-hibernation-waker:0.2.2@sha256:3ba261a60985decb6f142a5a85c24493cb8d19c289fa7453a2458b7904712462
```

Then allow inbound TCP on each game port + 10000 in the node's firewall (for example 35565 for 25565).

| Variable | Default | |
| --- | --- | --- |
| `PANEL_URL` | | Panel address (https) |
| `WAKER_TOKEN` | | Node token from the Wakers page |
| `PORT_OFFSET` | `10000` | Where sleeping ports are redirected |
| `POLL_SECONDS` | `5` | How often the panel is polled |
| `SESSION_SERVER` | `https://sessionserver.mojang.com` | Where online-mode players are verified |

Why `--network host` and `NET_ADMIN`: the waker has to add and remove NAT rules on the node and listen on the node's
addresses. Every other capability is dropped, the root filesystem is read-only, and every rule it created is removed
when it stops. See `SECURITY.md`.

## Code

| Module | |
| --- | --- |
| `pelican_waker/minecraft.py` | the bit of the Minecraft Java protocol needed: handshake, server list, login start, disconnect, probing a server |
| `pelican_waker/nat.py` | the iptables redirects |
| `pelican_waker/auth.py` | verifying a player with Mojang, as an online-mode server does |
| `pelican_waker/panel.py` | client of the plugin's waker API |
| `pelican_waker/sleeper.py` | one sleeping server: holds its port, wakes it, hands the port back |
| `pelican_waker/ratelimit.py` | per-IP connection limit |
| `pelican_waker/config.py`, `state.py` | environment and limits; what is remembered between restarts |
| `pelican_waker/__main__.py` | the poll loop |

Python 3.11+, standard library plus `cryptography` (requirements.txt).

## Build and test

```
python -m unittest discover -s tests -t .
docker build -t pelican-hibernation-waker:dev .
```
