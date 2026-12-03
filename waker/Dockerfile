# Pelican Hibernation waker: answers sleeping servers' ports on a node and asks the panel to start them.
FROM python:3.13-alpine
RUN apk add --no-cache iptables \
 && pip install --no-cache-dir cryptography==44.0.0
WORKDIR /app
COPY pelican_waker/ /app/pelican_waker/
ENV PYTHONUNBUFFERED=1 PYTHONDONTWRITEBYTECODE=1 STATE_DIR=/data
VOLUME /data
# Root is needed for iptables; run it with --cap-drop ALL --cap-add NET_ADMIN (see README).
ENTRYPOINT ["python", "-m", "pelican_waker"]
LABEL org.opencontainers.image.title="pelican-hibernation-waker" \
      org.opencontainers.image.description="Node agent of the Server Hibernation plugin for Pelican Panel" \
      org.opencontainers.image.source="https://github.com/leojacondev/pelican-server-hibernation" \
      org.opencontainers.image.licenses="MIT"
