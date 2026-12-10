# The lightweight SCIM source the integration suite and local SCIM test runs push to. The upstream image (pinned
# by digest) is a Laravel application with the package's example SCIM config; it does not keep externalId, returns
# nested schema attributes, reports duplicate names with 400 instead of 409, and pages by item index. The files
# copied below add the fields the sync uses and the behaviour Authentik shows, and the image starts from an empty
# database.
FROM ghcr.io/limosa-io/laravel-scim-server@sha256:e76135e9b3311cbc8af1fbec978becae4308c8f3decbd6bcc8b548f49d46105b

# The package's ResourceController skips startIndex - 1. Authentik derives the page from startIndex divided by the
# page size, which is what the client follows; patch the one line so the test source pages the same way.
RUN php -r ' \
    $file = "/laravel-scim-server/src/Http/Controllers/ResourceController.php"; \
    $source = file_get_contents($file); \
    $old = "\$resourceObjects = \$resourceObjects->skip(\$startIndex - 1)->take(\$count);"; \
    $new = "\$page = max(intdiv(\$startIndex, max(\$count, 1)), 1);\n            \$resourceObjects = \$resourceObjects->skip((\$page - 1) * max(\$count, 1))->take(\$count);"; \
    if (!str_contains($source, $old)) { fwrite(STDERR, "ResourceController pagination line not found\n"); exit(1); } \
    file_put_contents($file, str_replace($old, $new, $source)); \
'

COPY app/ /example/app/
COPY database/migrations/ /example/database/migrations/

# Start from a fresh, empty database and run the migrations so only what the tests create is on the source.
RUN rm -f /example/database.sqlite && \
    touch /example/database.sqlite && \
    cd /example && \
    php artisan migrate --force
