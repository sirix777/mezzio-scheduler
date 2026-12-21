<?php

declare(strict_types=1);

// Stands in for vendor/bin/laminas: argv[1] is the command name, the first task argument selects the behaviour.
$argv = $_SERVER['argv'];
$mode = $argv[2] ?? '';
$file = $argv[3] ?? '';

$sleep = static function() use ($file): void {
    \sleep(1);
    \file_put_contents($file, 'done');
};

switch ($mode) {
    case 'ok':
        break;

    case 'fail':
        exit(3);

    case 'sleep':
        $sleep();

        break;

    case 'meet':
        \touch($file);
        for ($i = 0; $i < 100 && ! \file_exists($argv[4]); ++$i) {
            \usleep(100_000);
        }

        exit(100 === $i ? 1 : 0);

    case 'args':
        \file_put_contents($file, \json_encode(\array_slice($argv, 4), JSON_THROW_ON_ERROR));

        break;

    case 'flood':
        $chunk = \str_repeat('x', 1024);
        for ($i = 0; $i < 1024; ++$i) {
            \fwrite(STDOUT, $chunk);
            \fwrite(STDERR, $chunk);
        }

        break;

    case 'tags':
        echo '<info>x</info>';

        break;

    case 'term-parent':
        \posix_kill(\posix_getppid(), SIGTERM);

        $sleep();

        break;

    case 'term-parent-and-fail':
        \posix_kill(\posix_getppid(), SIGTERM);

        exit(3);

    case 'kill':
        \posix_kill(\posix_getpid(), SIGKILL);

        break;
}
