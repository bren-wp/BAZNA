<?php
/** Local authorized operator tool; no HTTP access or publication effects. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/src/Core.php';
use Brendigo\Bazna\Core;

try {
    $core = new Core((string) getenv('BAZNA_PRIVATE_DIR'), (string) getenv('BAZNA_PUBLIC_URL'));
    $core->ensurePrivate();
    if ($argc === 2 && $argv[1] === 'checkpoint') {
        $result = $core->exemptionCheckpoint();
    } elseif ($argc === 2 && $argv[1] === 'verify-checkpoint') {
        $bytes = stream_get_contents(STDIN, 4097);
        if (!is_string($bytes) || strlen($bytes) > 4096) throw new RuntimeException('Neispravna kontrolna vrijednost.');
        $input = json_decode($bytes, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($input)) throw new RuntimeException('Neispravna kontrolna vrijednost.');
        $result = $core->verifyExemptionCheckpoint($input);
    } elseif ($argc === 6 && $argv[1] === 'status') {
        $result = $core->exemptionAssessmentStatus($argv[2], $argv[3], $argv[4], $argv[5]);
    } elseif ($argc === 6 && $argv[1] === 'record') {
        // Read evidence and optimistic revisions from private STDIN, never argv.
        $bytes = stream_get_contents(STDIN, 16385);
        if (!is_string($bytes) || strlen($bytes) > 16384) throw new RuntimeException('Neispravan unos.');
        $input = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($input) || !is_array($input['facts'] ?? null) ||
            !is_string($input['row_revision'] ?? null) || !is_string($input['register_head'] ?? null)) {
            throw new RuntimeException('Neispravna procjena.');
        }
        $event = $core->recordExemptionAssessment($argv[2], $argv[3], $argv[4], $argv[5],
            $input['facts'], (string) getenv('BAZNA_REVIEW_OPERATOR'), $input['row_revision'], $input['register_head']);
        // Never echo private evidence into terminal logs.
        $result = ['status' => $event['assessment']['status'], 'event' => $event['hash'],
            'may_omit_from_feed' => false];
    } else {
        throw new RuntimeException('Neispravna naredba.');
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, "BAZNA: provjera registra nije dovršena. Provjerite ovlasti, unos, reviziju i integritet.\n");
    exit(1);
}
