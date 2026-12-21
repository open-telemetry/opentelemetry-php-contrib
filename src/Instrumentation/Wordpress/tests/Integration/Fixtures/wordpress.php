<?php

declare(strict_types=1);

/*
 * Stand-ins for the WordPress functions and classes the instrumentation hooks.
 * The extension matches hooks by name, so these only need the right names, and
 * enough of WordPress's call structure to test span nesting.
 */

function wp_initial_constants(): void
{
}

function get_single_template(): string
{
    return 'single.php';
}

class WP
{
    public function main(string|array $query_args = ''): void
    {
        $this->init();
        $this->parse_request($query_args);
        $this->send_headers();
        $this->query_posts();
        $this->handle_404();
        $this->register_globals();
    }

    public function init(): void
    {
    }

    public function parse_request(string|array $extra_query_vars = ''): bool
    {
        return true;
    }

    public function send_headers(): void
    {
    }

    public function query_posts(): void
    {
    }

    public function handle_404(): void
    {
    }

    public function register_globals(): void
    {
    }
}

class wpdb
{
    public function __construct(string $dbuser, string $dbpassword, string $dbname, string $dbhost)
    {
        $this->db_connect();
    }

    public function db_connect(bool $allow_bail = true): bool
    {
        return true;
    }

    /** @phpstan-impure */
    public function query(string $query): int|bool
    {
        return 0;
    }

    /** @phpstan-impure */
    public function close(): bool
    {
        return true;
    }
}
