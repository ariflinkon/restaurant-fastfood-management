<?php

/*
 * Writes the first .env on the server. Every secret is made here and never printed.
 * Usage: RESTO_DB=name RESTO_DB_PASS=temporary php deploy/configure.php <.env of the website>
 * The user of the database has its name. The password it is given works once: a new random one replaces it straight away.
 */

$target = dirname(__DIR__).'/.env';
if (file_exists($target)) {
    exit("The .env file is there already. Nothing changed.\n");
}
[$name, $temporary] = [getenv('RESTO_DB'), getenv('RESTO_DB_PASS')];
if (! $name || ! $temporary) {
    fwrite(STDERR, "RESTO_DB and RESTO_DB_PASS are needed.\n");
    exit(1);
}
// The shared secret is in the .env of the website already. It is copied, never printed.
if (! preg_match('/^RESTO_TOOL_SECRET=(\w{64})$/m', (string) @file_get_contents($argv[1] ?? ''), $shared)) {
    fwrite(STDERR, "RESTO_TOOL_SECRET is not in the .env of the website.\n");
    exit(1);
}

$password = 'Aa1'.bin2hex(random_bytes(20));
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$database = new PDO("mysql:host=127.0.0.1;dbname=$name", $name, $temporary, $options);

$lines = (string) file_get_contents(dirname(__DIR__).'/.env.example');
foreach ([
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'APP_URL' => 'https://geckox.net/resto',
    'DB_DATABASE' => $name, 'DB_USERNAME' => $name, 'DB_PASSWORD' => $password, 'RESTO_TOOL_SECRET' => $shared[1],
] as $setting => $value) {
    $lines = preg_replace("/^$setting=.*$/m", "$setting=$value", $lines, 1, $found);
    if ($found !== 1) {
        fwrite(STDERR, "$setting is missing in .env.example.\n");
        exit(1);
    }
}
umask(0077);
file_put_contents($target, $lines);   // before the password changes, so that the new one can never be lost
$database->exec('SET PASSWORD = PASSWORD('.$database->quote($password).')');
new PDO("mysql:host=127.0.0.1;dbname=$name", $name, $password, $options);
echo "The .env file is ready, with a new database password.\n";
