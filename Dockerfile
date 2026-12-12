FROM php:8.3-cli-bookworm

ENV DEBIAN_FRONTEND=noninteractive \
    PATH="/opt/venv/bin:${PATH}" \
    PLAYWRIGHT_BROWSERS_PATH=/ms-playwright \
    PYTHONUNBUFFERED=1

WORKDIR /app

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        libcurl4-openssl-dev \
        libonig-dev \
        libsqlite3-dev \
        python3 \
        python3-venv \
    && docker-php-ext-install -j"$(nproc)" curl mbstring pdo_sqlite \
    && python3 -m venv /opt/venv \
    && rm -rf /var/lib/apt/lists/*

COPY requirements.txt /app/requirements.txt

RUN python -m pip install --no-cache-dir -r requirements.txt \
    && python -m playwright install --with-deps chromium \
    && rm -rf /var/lib/apt/lists/*

COPY --chown=www-data:www-data . /app

RUN mkdir -p /app/02_Results/jobs /app/backend/database \
    && chown -R www-data:www-data /app/02_Results /app/backend/database \
    && chmod -R a+rX /ms-playwright

EXPOSE 10000

USER www-data

CMD ["sh", "-c", "php -S 0.0.0.0:${PORT:-10000} -t /app /app/router.php"]
