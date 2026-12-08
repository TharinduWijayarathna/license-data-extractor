<?php

/**
 * Project defaults — literal array only (Runway-safe).
 *
 * Copy to config.php (composer create-project does this for you).
 * Secrets and deploy-specific values belong in .env (see .env.example).
 *
 * Do NOT put $_ENV expressions here: `runway config:set` rewrites this
 * file as static literals and would bake resolved secrets into the file.
 *
 * Side effects (timezone, error_reporting, flight.* settings) live in
 * bootstrap.php so Runway only rewrites the data block.
 */
return [
    'app' => [
        'env' => 'development',
        'debug' => true,
        // Trailing slash is normalized at runtime (Config::baseUrl()).
        // Use '/' for app root, or a subpath like '/myapp' / '/myapp/'.
        'base_url' => '/',
        'timezone' => 'UTC',
    ],
    'database' => [
        // sqlite (default — works after create-project with no MySQL)
        // or mysql. Empty string disables DB registration and post/demo routes.
        'driver' => 'sqlite',
        'host' => 'localhost',
        'dbname' => '',
        'user' => '',
        'password' => '',
        'file_path' => __DIR__ . '/../../database.sqlite',
        'charset' => 'utf8mb4',
    ],
    'session' => [
        'prefix' => 'flight_sess_',
        // null = system temp /flight_sessions (see flightphp/session docs)
        'save_path' => null,
    ],
    'ollama' => [
        // Local model server (ollama.com); override with OLLAMA_BASE_URL / OLLAMA_MODEL in .env.
        'base_url' => 'http://localhost:11434',
        // Must be pulled first (`ollama pull qwen3.5:4b`) and read images to handle PDFs.
        'model' => 'qwen3.5:4b',
        // Thinking mode is much slower and small models can loop; off is fast and accurate enough.
        'think' => false,
        // Context window in tokens (num_ctx); long or multi-page documents may need more.
        'context_length' => 8192,
        // Seconds per document; the first call also loads the model into memory.
        'timeout' => 300,
    ],
    'licences' => [
        // Storage locations; override in .env (LICENCE_*) when deploying.
        'incoming_dir' => __DIR__ . '/../../storage/licences/incoming',
        'processed_dir' => __DIR__ . '/../../storage/licences/processed',
        'master_xlsx' => __DIR__ . '/../../storage/licences/Master_Licences.xlsx',
        'log_file' => __DIR__ . '/../log/licence_agent.log',
        // Per-file limit for web uploads (PHP's upload_max_filesize must allow it too)
        'max_upload_mb' => 20,
        // Job queue (needs the database + `php runway migrate`; without it runs are synchronous)
        'queue' => [
            // background: web uploads start a detached `licences:process` run (uses exec)
            // inline: process in the web request's PHP after the response is sent (no exec / cron;
            //         use on shared hosting such as cPanel where Imunify360 blocks exec)
            // none: leave jobs for `licences:work` or the cron schedule
            'dispatch' => 'background',
            // CLI php used for background runs ('' = auto-detect)
            'php_binary' => '',
            'max_attempts' => 3,
            // Retry back-off in seconds, doubled per attempt (60s, 120s, ...)
            'retry_after' => 60,
            // A job "processing" longer than this is assumed abandoned and re-queued
            'stale_after' => 900,
        ],
    ],
    'api' => [
        // Secret: set API_KEYS in .env (comma-separated, one per integration).
        // Empty = the /api/v1 endpoints are disabled.
        'keys' => '',
    ],
    'runway' => [
        'index_root' => 'public/index.php',
        'app_root' => 'app/',
    ],
];
