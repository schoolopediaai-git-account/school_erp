<?php

use Illuminate\Support\Str;
use Pdo\Mysql;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'sqlite'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => 'DEFERRED',
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            // Tests (and `artisan --env=testing`) always use the one test
            // database named in .env, never the dev database (owner, 2026-10-15).
            'database' => env('APP_ENV') === 'testing'
                ? env('DB_TEST_DATABASE', 'school_erp_test')
                : env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        // The chatbot's own queries (chatbot-rag-plan.md §5, wall 4): the main
        // database through a SELECT-only user. Used only when
        // DB_READONLY_USERNAME is set; without it the chatbot runs its query
        // on the default connection inside a READ ONLY transaction.
        'chatbot_readonly' => [
            'driver' => env('DB_CONNECTION') === 'mariadb' ? 'mariadb' : 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('APP_ENV') === 'testing'
                ? env('DB_TEST_DATABASE', 'school_erp_test')
                : env('DB_DATABASE', 'laravel'),
            'username' => env('DB_READONLY_USERNAME', ''),
            'password' => env('DB_READONLY_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            // Tests (and `artisan --env=testing`) always use the one test
            // database named in .env, never the dev database (owner, 2026-10-15).
            'database' => env('APP_ENV') === 'testing'
                ? env('DB_TEST_DATABASE', 'school_erp_test')
                : env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        /*
         | Staff chat's own database (docs/design/staff-chat-plan.md 4). Every
         | CHAT_DB_* key left empty takes the main database's value, so a host
         | that allows only one database sets nothing but CHAT_DB_DATABASE -
         | or not even that, and the chat_ tables sit in the main database.
         | Tests always use the one test database, like the main connection.
         */
        'chat' => [
            'driver' => in_array(env('DB_CONNECTION'), ['mysql', 'mariadb'], true) ? env('DB_CONNECTION') : 'mysql',
            'url' => env('CHAT_DB_URL') ?: null,
            'host' => env('CHAT_DB_HOST') ?: env('DB_HOST', '127.0.0.1'),
            'port' => env('CHAT_DB_PORT') ?: env('DB_PORT', '3306'),
            'database' => env('APP_ENV') === 'testing'
                ? env('DB_TEST_DATABASE', 'school_erp_test')
                : (env('CHAT_DB_DATABASE') ?: env('DB_DATABASE', 'laravel')),
            'username' => env('CHAT_DB_USERNAME') ?: env('DB_USERNAME', 'root'),
            'password' => env('CHAT_DB_PASSWORD') ?: env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        /*
         | Smart class's own database (docs/design/smart-class-elibrary-plan.md
         | 5): subjects, chapters, topics, E-library PDFs and their open log.
         | Every SMARTCLASS_DB_* key left empty takes the main database's value,
         | so a host that allows only one database sets nothing but
         | SMARTCLASS_DB_DATABASE - or not even that, and the sc_ tables sit in
         | the main database. Tests always use the one test database.
         */
        'smartclass' => [
            'driver' => in_array(env('DB_CONNECTION'), ['mysql', 'mariadb'], true) ? env('DB_CONNECTION') : 'mysql',
            'url' => env('SMARTCLASS_DB_URL') ?: null,
            'host' => env('SMARTCLASS_DB_HOST') ?: env('DB_HOST', '127.0.0.1'),
            'port' => env('SMARTCLASS_DB_PORT') ?: env('DB_PORT', '3306'),
            'database' => env('APP_ENV') === 'testing'
                ? env('DB_TEST_DATABASE', 'school_erp_test')
                : (env('SMARTCLASS_DB_DATABASE') ?: env('DB_DATABASE', 'laravel')),
            'username' => env('SMARTCLASS_DB_USERNAME') ?: env('DB_USERNAME', 'root'),
            'password' => env('SMARTCLASS_DB_PASSWORD') ?: env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        /*
         | Gallery's own database (docs/design/gallery-plan.md 2): posts, their
         | photos / YouTube links and each user's saves. Every GALLERY_DB_* key
         | left empty takes the main database's value, so a host that allows
         | only one database sets nothing but GALLERY_DB_DATABASE - or not even
         | that, and the gallery_ tables sit in the main database. Tests always
         | use the one test database, like the main connection.
         */
        'gallery' => [
            'driver' => in_array(env('DB_CONNECTION'), ['mysql', 'mariadb'], true) ? env('DB_CONNECTION') : 'mysql',
            'url' => env('GALLERY_DB_URL') ?: null,
            'host' => env('GALLERY_DB_HOST') ?: env('DB_HOST', '127.0.0.1'),
            'port' => env('GALLERY_DB_PORT') ?: env('DB_PORT', '3306'),
            'database' => env('APP_ENV') === 'testing'
                ? env('DB_TEST_DATABASE', 'school_erp_test')
                : (env('GALLERY_DB_DATABASE') ?: env('DB_DATABASE', 'laravel')),
            'username' => env('GALLERY_DB_USERNAME') ?: env('DB_USERNAME', 'root'),
            'password' => env('GALLERY_DB_PASSWORD') ?: env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

    ],

];
