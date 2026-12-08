# bin/redis-dropin.sh — sourced by entrypoint.sh (wp-proudcity#2979).
# Same rule as wp-config.php: install the Redis drop-in only when WP_REDIS_HOST
# is set AND WP_REDIS_DATABASE is an explicit 0-15. Otherwise remove any drop-in
# so the site runs on WordPress's in-memory cache instead of another site's db 0.
#
# Usage: redis_dropin_install [src] [dest]
# entrypoint.sh calls it with no arguments; the optional paths exist only for
# bats. They are arguments, not env vars, so container env can't redirect the
# cp/rm to another path.

redis_dropin_install() {
    local src="${1:-/app/wordpress/wp-content/plugins/redis-cache/includes/object-cache.php}"
    local dest="${2:-/app/wordpress/wp-content/object-cache.php}"

    if [[ -z ${WP_REDIS_HOST:-} ]]; then
        return 0   # most of the test namespace: no Redis, no drop-in (unchanged)
    fi

    if [[ ${WP_REDIS_DATABASE:-} =~ ^([0-9]|1[0-5])$ ]]; then
        cp -f "$src" "$dest"
        return 0
    fi

    rm -f "$dest"
    printf 'ERROR: WP_REDIS_HOST is set but WP_REDIS_DATABASE=%q is not an index 0-15; running WITHOUT the Redis object cache (wp-proudcity#2979)\n' \
        "${WP_REDIS_DATABASE:-}" >&2
    return 0
}
