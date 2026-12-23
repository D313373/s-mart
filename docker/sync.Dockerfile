FROM python:3.12-slim-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends bash curl ca-certificates \
 && rm -rf /var/lib/apt/lists/*
WORKDIR /opt/smart/tools
COPY sync/ ./
RUN if [ -f requirements.txt ]; then pip install --no-cache-dir -r requirements.txt; fi \
 && ln -sf /usr/local/bin/python3 /usr/bin/python3 && chmod +x bin/*.sh && mkdir -p /opt/smart-discord-ops/state
CMD ["bash","-c","while true; do if [ -z \"$EBAY_REFRESH_TOKEN\" ]; then echo '[sync] eBay not connected yet: run python3 scripts/ebay_oauth.py, then restart this service'; sleep 300; else bin/inventory-sync.sh || true; sleep ${SYNC_INTERVAL_SECONDS:-600}; fi; done"]
