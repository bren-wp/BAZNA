<?php
/** Operator-only authenticated catalog backup / recovery to a new directory. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/src/Core.php';
use Brendigo\Bazna\Core;

try {
    $hex = (string) getenv('BAZNA_BACKUP_KEY_HEX');
    if (!preg_match('/^[a-fA-F0-9]{64}$/D', $hex)) throw new RuntimeException('Nedostaje zasebni ključ.');
    $key = hex2bin($hex);
    $site = (string) getenv('BAZNA_PUBLIC_URL');
    $storage = (string) getenv('BAZNA_PRIVATE_DIR');
    $core = new Core($storage, $site);
    if ($argc === 3 && $argv[1] === 'create') {
        $core->createIndependentBackup($argv[2], $key);
    } elseif ($argc === 3 && $argv[1] === 'daily') {
        // Caller schedules the command using cron/systemd; no silent pruning.
        $parent = realpath($argv[2]);
        if ($parent === false || !is_dir($parent)) throw new RuntimeException('Nedostaje mapa sigurnosnih kopija.');
        $target = $parent . '/bazna-' . gmdate('Y-m-d');
        if (is_dir($target)) {
            Core::verifyIndependentBackup($target, $key, $site);
        } else {
            $core->createIndependentBackup($target, $key);
        }
    } elseif ($argc === 3 && $argv[1] === 'verify') {
        Core::verifyIndependentBackup($argv[2], $key, $site);
    } elseif ($argc === 4 && $argv[1] === 'restore') {
        // Never allow the currently configured live directory to be restored
        // implicitly even if it is missing after an outage.
        $parent = realpath(dirname($argv[3]));
        $liveParent = realpath(dirname($storage));
        if ($parent !== false && $liveParent !== false &&
            $parent . '/' . basename($argv[3]) === $liveParent . '/' . basename($storage)) {
            throw new RuntimeException('Odaberite novu mapu za provjeru oporavka.');
        }
        Core::restoreIndependentBackup($argv[2], $argv[3], $key, $site);
    } else {
        throw new RuntimeException('Uporaba: backup.php create MAPA | daily RODITELJSKA_MAPA | verify MAPA | restore KOPIJA NOVA_MAPA');
    }
    echo "BAZNA: operacija uspješno provjerena.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "BAZNA: operacija nije dovršena. Provjerite konfiguraciju, integritet i odredište.\n");
    exit(1);
}
