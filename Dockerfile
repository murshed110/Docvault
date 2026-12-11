# Official FrankenPHP (Caddy + PHP 8.3) image on Debian Bookworm
# Debian Bookworm includes /etc/ssl/certs/ca-certificates.crt for TiDB Cloud TLS verification.
FROM dunglas/frankenphp:1-php8.3-bookworm

# Install required PHP extensions for DocVault (PDO MySQL, ZIP/DOCX, MIME, XML/DOM, cURL, OPcache)
RUN install-php-extensions \
    pdo_mysql \
    zip \
    fileinfo \
    mbstring \
    dom \
    xml \
    curl \
    opcache

# Use PHP's production ini defaults with DocVault security & runtime hardening
# Vercel serverless HTTP payloads are capped at 4.5 MB, so cap uploads at 4 MB
# (leaving ~0.5 MB headroom for multipart form headers and metadata).
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf '%s\n' \
        'expose_php = Off' \
        'display_errors = Off' \
        'log_errors = On' \
        'error_log = /dev/stderr' \
        'upload_max_filesize = 4M' \
        'post_max_size = 4500K' \
        'memory_limit = 128M' \
        'opcache.enable = 1' \
        'opcache.validate_timestamps = 0' \
        > "$PHP_INI_DIR/conf.d/99-docvault.ini"

WORKDIR /app

# Copy Caddyfile and application source (private/local files excluded via .dockerignore)
COPY Caddyfile /etc/frankenphp/Caddyfile
COPY . /app
RUN rm -f /app/Caddyfile

# Align DocVault app upload limit with Vercel's 4.5 MB payload cap (overridable via env)
ENV MAX_UPLOAD_BYTES=4194304

# Ensure Vercel's dynamic PORT contract works (defaults to 80)
ENV PORT=80
EXPOSE 80

CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
