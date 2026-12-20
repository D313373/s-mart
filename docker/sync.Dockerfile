FROM python:3.12-slim-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends bash curl ca-certificates \
 && rm -rf /var/lib/apt/lists/*
WORKDIR /opt/smart/tools
COPY sync/ ./
RUN if [ -f requirements.txt ]; then pip install --no-cache-dir -r requirements.txt; fi \
 && chmod +x bin/*.sh && mkdir -p /opt/smart-discord-ops/state
CMD ["bash","-c","while true; do bin/inventory-sync.sh || true; sleep ${SYNC_INTERVAL_SECONDS:-600}; done"]
