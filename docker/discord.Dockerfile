FROM node:22-bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends python3 python3-pip curl ca-certificates \
 && rm -rf /var/lib/apt/lists/*
WORKDIR /opt/smart-discord-ops
COPY discord/package.json discord/package-lock.json ./
RUN npm ci
COPY discord/ ./
RUN pip3 install --break-system-packages --no-cache-dir -r mail-intake/requirements.txt
RUN mkdir -p state
