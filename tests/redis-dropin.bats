#!/usr/bin/env bats
# bats suite for bin/redis-dropin.sh (wp-proudcity#2979).
#
# Each test sources the helper in a fresh bash subshell with
# src/dest arguments pointing at files under a per-test temp dir, so
# nothing touches a real wp-content. WP_REDIS_HOST/WP_REDIS_DATABASE are set
# explicitly per test. stdout and stderr are captured separately.
#
# Run with: bats tests/redis-dropin.bats

setup() {
    HERE="$BATS_TEST_DIRNAME"
    export REDIS_DROPIN_SCRIPT="$HERE/../bin/redis-dropin.sh"
    WORK="$(mktemp -d)"
    export WORK
    export REDIS_DROPIN_TEST_SRC="$WORK/src-object-cache.php"
    export REDIS_DROPIN_TEST_DEST="$WORK/object-cache.php"
    echo "<?php // drop-in" > "$REDIS_DROPIN_TEST_SRC"
    unset WP_REDIS_HOST WP_REDIS_DATABASE
}

teardown() {
    rm -rf "$WORK"
}

# install: run redis_dropin_install; stdout -> $output, stderr -> $WORK/stderr
install_dropin() {
    run bash -c 'source "$REDIS_DROPIN_SCRIPT"; redis_dropin_install "$REDIS_DROPIN_TEST_SRC" "$REDIS_DROPIN_TEST_DEST" 2>"$WORK/stderr"'
}

assert_installed() {
    [ "$status" -eq 0 ]
    [ -f "$REDIS_DROPIN_TEST_DEST" ]
    [ ! -s "$WORK/stderr" ]
}

assert_rejected() {
    [ "$status" -eq 0 ]
    [ -z "$output" ]
    [ ! -e "$REDIS_DROPIN_TEST_DEST" ]
    [ "$(wc -l < "$WORK/stderr")" -eq 1 ]
    [[ "$(cat "$WORK/stderr")" == ERROR:* ]]
}

@test "host and DB 0 installs the drop-in" {
    export WP_REDIS_HOST=x WP_REDIS_DATABASE=0
    install_dropin
    assert_installed
}

@test "host \"0\" counts as set (wp-config uses a non-empty check, not truthiness)" {
    export WP_REDIS_HOST=0 WP_REDIS_DATABASE=3
    install_dropin
    assert_installed
}

@test "host and DB 15 installs the drop-in" {
    export WP_REDIS_HOST=x WP_REDIS_DATABASE=15
    install_dropin
    assert_installed
}

@test "host with DB unset: no drop-in, stale one removed, ERROR on stderr" {
    export WP_REDIS_HOST=x
    echo stale > "$REDIS_DROPIN_TEST_DEST"
    install_dropin
    assert_rejected
}

@test "host with empty DB: no drop-in, stale one removed, ERROR on stderr" {
    export WP_REDIS_HOST=x WP_REDIS_DATABASE=''
    echo stale > "$REDIS_DROPIN_TEST_DEST"
    install_dropin
    assert_rejected
}

@test "host with DB 16 is rejected" {
    export WP_REDIS_HOST=x WP_REDIS_DATABASE=16
    install_dropin
    assert_rejected
}

@test "host with DB -1 is rejected" {
    export WP_REDIS_HOST=x WP_REDIS_DATABASE=-1
    install_dropin
    assert_rejected
}

@test "host with DB 03 (leading zero) is rejected" {
    export WP_REDIS_HOST=x WP_REDIS_DATABASE=03
    install_dropin
    assert_rejected
}

@test "host with DB ' 3' (leading space) is rejected" {
    export WP_REDIS_HOST=x WP_REDIS_DATABASE=' 3'
    install_dropin
    assert_rejected
}

@test "host with DB abc is rejected" {
    export WP_REDIS_HOST=x WP_REDIS_DATABASE=abc
    install_dropin
    assert_rejected
}

@test "host with DB '3\\n' (embedded newline) is rejected with a single-line log" {
    export WP_REDIS_HOST=x WP_REDIS_DATABASE=$'3\n'
    install_dropin
    assert_rejected
}

@test "no host with DB 3: nothing installed, nothing logged" {
    export WP_REDIS_DATABASE=3
    install_dropin
    [ "$status" -eq 0 ]
    [ -z "$output" ]
    [ ! -e "$REDIS_DROPIN_TEST_DEST" ]
    [ ! -s "$WORK/stderr" ]
}

@test "no host and no DB: nothing installed, nothing logged" {
    install_dropin
    [ "$status" -eq 0 ]
    [ -z "$output" ]
    [ ! -e "$REDIS_DROPIN_TEST_DEST" ]
    [ ! -s "$WORK/stderr" ]
}
