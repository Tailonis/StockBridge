FROM python:3.12-slim
RUN apt-get update && apt-get install -y --no-install-recommends chromium chromium-driver fonts-liberation \
    && rm -rf /var/lib/apt/lists/*
RUN pip install --no-cache-dir selenium==4.34.2 openapi-core==0.19.5 requests==2.32.5
WORKDIR /review
