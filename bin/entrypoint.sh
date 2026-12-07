#!/bin/bash
set -e

# Clone private repos
if [[ $GOOGLE_GIT_TOKEN ]]; then

    # Fail silently if a git repo fails to clone
    set +e

    # Write SSH key so git can clone private GitHub repos
    if [[ $GITHUB_SSH_KEY ]]; then
        mkdir -p "$HOME/.ssh"
        printf '%s\n' "${GITHUB_SSH_KEY}" >"$HOME/.ssh/id_rsa"
        chmod 600 "$HOME/.ssh/id_rsa"
    fi

    # Clone one entry from WORDPRESS_PLUGINS or WORDPRESS_THEMES.
    #
    # An entry may pin a version by appending #<tag-or-branch> to the repo URL:
    #   git@github.com:FileToWeb/filetoweb-integration.git#0.1.48
    #
    # Entries with no #<ref> keep the previous behaviour and track default-branch
    # HEAD, so every pod start picks up whatever upstream last pushed. Pinning
    # exists because that made an upstream release able to reach production
    # without a deploy on our side (wp-proudcity#2902).
    #
    # A pin that cannot be resolved leaves the repo uninstalled rather than
    # falling back to HEAD -- silently installing an unintended version is the
    # exact failure the pin is meant to prevent.
    clone_repo_entry() {
        local entry="$1"
        local label="$2"
        local repo="${entry%%#*}"
        local ref=""

        [[ "$entry" == *"#"* ]] && ref="${entry#*#}"

        if [[ -z "$repo" ]]; then
            return
        fi

        if [[ -z "$ref" ]]; then
            git clone -- "$repo" && record_clone_sha "$label" "$repo"
            echo "Adding ${label} repo: ${repo} in $(pwd) (unpinned, default branch)"
            return
        fi

        # Options stay ahead of `--` so the repo URL can still never be read as
        # an option (argument injection, CVE-2018-17456 -- see commit ca548bc).
        # A pinned clone always lands on a detached HEAD; the advice block that
        # git prints for that is a page of noise per plugin in the pod logs.
        if git -c advice.detachedHead=false clone --depth 1 --branch "$ref" -- "$repo"; then
            record_clone_sha "$label" "$repo"
            echo "Adding ${label} repo: ${repo} in $(pwd) pinned at ${ref}"
        else
            echo "WARNING: could not clone ${repo} at ref ${ref}; ${label} not installed"
        fi
    }

    # Record the commit each clone landed on, because the .git directories are
    # removed further down (pc-dev-issues#542) and the SBOM
    # (proudcity-kubernetes bin/sbom.sh) needs the commit to tell when an
    # unpinned plugin changed. One line per clone: kind, dir, repo, sha.
    # Lives in $HOME (/var/www), outside the docroot (/app/wordpress), and is
    # rewritten on every start so it only ever describes this pod's clones.
    GIT_SHAS_FILE="$HOME/git-shas.tsv"
    : >"$GIT_SHAS_FILE"
    record_clone_sha() {
        local label="$1"
        local repo="$2"
        local dir sha
        dir="$(basename "$repo" .git)"
        sha="$(git -C "$dir" rev-parse HEAD 2>/dev/null)" || return 0
        # Never write credentials from an https://user:token@host/ URL to disk.
        [[ "$repo" =~ ^(https?://)[^/]*@(.*)$ ]] && repo="${BASH_REMATCH[1]}${BASH_REMATCH[2]}"
        printf '%s\t%s\t%s\t%s\n' "$label" "$dir" "$repo" "$sha" >>"$GIT_SHAS_FILE"
    }

    # Install other non-free plugins
    echo "Adding non-free plugins"
    cd /app/wordpress/wp-content/plugins

    # Add custom themes, comma separated. Ensure that we fail silently.
    if [[ $WORDPRESS_THEMES ]]; then
        cd /app/wordpress/wp-content/themes
        IFS=',' read -ra themes <<< "$WORDPRESS_THEMES"
        for s in "${themes[@]}"; do
            clone_repo_entry "$s" "theme"
        done
    fi

    # Add custom plugins, comma separated. Ensure that we fail silently.
    # just need to trigger a full new build
    if [[ $WORDPRESS_PLUGINS ]]; then
        cd /app/wordpress/wp-content/plugins
        IFS=',' read -ra plugins <<< "$WORDPRESS_PLUGINS"
        for s in "${plugins[@]}"; do
            clone_repo_entry "$s" "plugin"
        done
    fi

    # Add wordpress.org plugins, comma separated
    if [[ $WORDPRESSORG_PLUGINS ]]; then
        cd /app/wordpress/wp-content/plugins
        IFS=',' read -ra org_plugins <<< "$WORDPRESSORG_PLUGINS"
        for s in "${org_plugins[@]}"; do
            curl -O -L "http://downloads.wordpress.org/plugin/${s}.zip" && unzip "${s}.zip" && rm "${s}.zip"
            echo "Adding WP.org plugin: ${s} in $(pwd)"
        done
    fi

    # Add support for Business directory plugin (for ELGL)
    if [ -d "/app/wordpress/wp-content/plugins/business-directory" ]; then
        echo "Adding Business Directory Plugin"
        # @todo: `mv` doesn't work because of a Docker FS bug: https://github.com/docker/docker/issues/4570
        cp -r /app/wordpress/wp-content/plugins/business-directory/* /app/wordpress/wp-content/plugins
        rm -r /app/wordpress/wp-content/plugins/business-directory
    fi

    # adding the proper domain to our security.txt file
    echo "Fixing security.txt domain"
    sed -i "s/URL/$HOST/g" "/app/wordpress/.well-known/security.txt"

    htaccess=/app/wordpress/.htaccess
    bots_csv=/app/wordpress/bots.csv

    # Route /robots.txt through WordPress so the proud-robots.php mu-plugin owns the output (wp-proudcity#2846)
    tmp_htaccess="$(mktemp)"
    tmp_block="$(mktemp)"

    # Remove any previous managed block to avoid duplicates on restart
    sed '/^# BEGIN Managed: Dynamic robots.txt$/,/^# END Managed: Dynamic robots.txt$/d' "$htaccess" >"$tmp_htaccess"
    mv "$tmp_htaccess" "$htaccess"

    {
        echo "# BEGIN Managed: Dynamic robots.txt"
        echo "<IfModule mod_rewrite.c>"
        echo "RewriteEngine On"
        echo "RewriteRule ^robots\\.txt\$ /index.php [L]"
        echo "</IfModule>"
        echo "# END Managed: Dynamic robots.txt"
        echo ""
    } >"$tmp_block"

    cat "$tmp_block" "$htaccess" >"$tmp_htaccess"
    mv "$tmp_htaccess" "$htaccess"
    rm -f "$tmp_block"

    echo "Added dynamic robots.txt rewrite to top of ${htaccess}"

    # Domain redirects (REDIRECTS / REDIRECTS_KEEP_PATH) sit above the WordPress rules and the robots rewrite (wp-proudcity#3000)
    source /app/bin/htaccess-redirects.sh
    htaccess_redirects_apply "$htaccess"

    # Block bots at the top of .htaccess (bots.csv: one regex fragment per line; blank lines and # comments allowed)
    if [[ -f "$bots_csv" ]]; then
        tmp_htaccess="$(mktemp)"
        tmp_block="$(mktemp)"

        # Remove any previous managed block to avoid duplicates on restart
        sed '/^# BEGIN Managed: Blocked Bots$/,/^# END Managed: Blocked Bots$/d' "$htaccess" >"$tmp_htaccess"
        mv "$tmp_htaccess" "$htaccess"

        # Build the block in a temp file
        echo "# BEGIN Managed: Blocked Bots" >>"$tmp_block"
        echo "<IfModule mod_rewrite.c>" >>"$tmp_block"
        echo "RewriteEngine On" >>"$tmp_block"

        have_any=0
        last_line_is_or=0

        while IFS= read -r bot || [[ -n "$bot" ]]; do
            # Strip leading/trailing whitespace
            bot="$(echo "$bot" | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')"

            # Skip blank lines and comments
            [[ -z "$bot" ]] && continue
            [[ "$bot" =~ ^# ]] && continue

            echo "RewriteCond %{HTTP_USER_AGENT} ${bot} [NC,OR]" >>"$tmp_block"
            have_any=1
            last_line_is_or=1
        done <"$bots_csv"

        # Only add rule if we actually wrote at least one condition
        if [[ $have_any -eq 1 ]]; then
            # Remove trailing OR on the last RewriteCond
            sed -i '$ s/ \[NC,OR\]$/ [NC]/' "$tmp_block"

            echo "RewriteRule ^ - [F,L]" >>"$tmp_block"
            echo "</IfModule>" >>"$tmp_block"
            echo "# END Managed: Blocked Bots" >>"$tmp_block"
            echo "" >>"$tmp_block"

            # Prepend the block to the htaccess file
            cat "$tmp_block" "$htaccess" >"$tmp_htaccess"
            mv "$tmp_htaccess" "$htaccess"

            echo "Added blocked bot rules (from ${bots_csv}) to top of ${htaccess}"
        else
            # No bots found; do not modify htaccess further (beyond removing old block above)
            echo "No bot entries found in ${bots_csv}; skipping bot block insert"
        fi

        rm -f "$tmp_block"
    fi

fi

# Remove .git directories from plugins and themes (pc-dev-issues#542). The
# Dockerfile strips the composer-installed ones; this catches the repos cloned
# above from WORDPRESS_PLUGINS / WORDPRESS_THEMES. Nothing at runtime needs
# them, and Apache would otherwise serve the full source and history.
# Scoped to plugins/ and themes/ only -- never uploads, which is GCS-backed.
#
# Local docker setups that bind-mount a working copy over /app/wordpress (see
# docker-compose.yml.example) must set STRIP_GIT_DIRS=0, or this deletes the
# .git directories in the developer's checkout.
if [[ "${STRIP_GIT_DIRS:-1}" != "0" ]]; then
    # Never fail the container over this (Apache's dot-path rule still blocks
    # access), but say so in the pod log if something was left behind.
    find /app/wordpress/wp-content/plugins /app/wordpress/wp-content/themes -name .git -prune -exec rm -rf {} + \
        || echo "WARNING: could not remove every .git directory from plugins/themes (pc-dev-issues#542)"
else
    echo "STRIP_GIT_DIRS=0: leaving .git directories in plugins and themes"
fi

# robots.txt is owned by the proud-robots.php mu-plugin via WordPress's robots_txt filter
# (wp-proudcity#2846). Remove any leftover physical file so Apache doesn't serve it
# before WP gets the request.
rm -f /app/wordpress/robots.txt

# Set up php.ini config defaults
export PHP_MEMORY_LIMIT=${PHP_MEMORY_LIMIT:-"128M"}
export UPLOAD_MAX_FILESIZE=${UPLOAD_MAX_FILESIZE:-"25M"}

# Size Apache's prefork MaxRequestWorkers to the pod's cgroup memory limit (wp-proudcity#2980)
source /app/bin/apache-workers.sh
apache_workers_compute

# enable redis requires the Redis Cache plugin to be active
echo "Enabling Redis"
# stdout to /dev/null: a WP_DEBUG warning printed to stdout must not be able to forge a
# proud-admin-grant-log event line (pc-dev-issues#526). stderr stays.
wp plugin activate redis-cache >/dev/null

# Install the object-cache.php drop-in directly instead of `wp redis enable`,
# which flushes the site's Redis database every time the container starts
# (wp-proudcity#2971). Sites without WP_REDIS_HOST (most of the test namespace)
# get no drop-in, same as before when `wp redis enable` failed to connect.
if [[ -n $WP_REDIS_HOST ]]; then
    cp -f /app/wordpress/wp-content/plugins/redis-cache/includes/object-cache.php /app/wordpress/wp-content/object-cache.php
fi

exec "$@"
