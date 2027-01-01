<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Skill update signing (Ed25519, detached). See RELEASING.md, "Signed skill updates".
//   keygen <key-file>
//       writes a new secret key to <key-file>, prints the public key
//   sign <skill-id> --against <skills-dir> --min-prosper202 <version> [--notes <text>] [--out <file>] [--from <skills-dir>]
//       signs the skills.json entry and skill-text for <skill-id> (this tree's, or --from's) with the key in
//       $P202_SKILL_SIGNING_KEY under the id $P202_SKILL_SIGNING_KEY_ID, then checks the
//       envelope as a release shipping <skills-dir> would, and writes it to <file> or stdout

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

use Prosper202\Skills\SkillBundle;
use Prosper202\Skills\SkillUpdate;

$fail = static function (string $message): never {
    fwrite(STDERR, "sign-skill-update: {$message}\n");
    exit(1);
};

if (!function_exists('sodium_crypto_sign_detached')) {
    $fail('PHP has no sodium extension');
}

$command = $argv[1] ?? '';
$args = array_slice($argv, 2);

if ($command === 'keygen') {
    if (count($args) !== 1) {
        $fail('usage: sign-skill-update.php keygen <secret-key-file>');
    }
    $file = $args[0];
    if (file_exists($file)) {
        $fail("{$file} already exists; not overwriting a key");
    }
    $pair = sodium_crypto_sign_keypair();
    umask(0077);
    $handle = fopen($file, 'x');
    if ($handle === false || !chmod($file, 0600)) {
        $fail("cannot create {$file}");
    }
    $secretKey = base64_encode(sodium_crypto_sign_secretkey($pair));
    $written = fwrite($handle, $secretKey);
    if ($written !== strlen($secretKey) || !fclose($handle)) {
        @unlink($file);
        $fail("cannot write {$file}");
    }
    echo base64_encode(sodium_crypto_sign_publickey($pair)), PHP_EOL;
    exit(0);
}

$usage = 'usage: sign-skill-update.php sign <skill-id> --against <skills-dir> --min-prosper202 <version> [--notes <text>] [--out <file>] [--from <skills-dir>] | keygen <secret-key-file>';
if ($command !== 'sign' || $args === []) {
    $fail($usage);
}

$id = array_shift($args);
$options = ['against' => null, 'min-prosper202' => null, 'notes' => '', 'out' => null, 'from' => $root . '/202-config/Skills'];
while ($args !== []) {
    $flag = array_shift($args);
    $name = str_starts_with($flag, '--') ? substr($flag, 2) : '';
    if (!array_key_exists($name, $options) || $args === []) {
        $fail("unknown or empty option {$flag}; {$usage}");
    }
    $options[$name] = array_shift($args);
}
if ($options['against'] === null || $options['min-prosper202'] === null) {
    $fail($usage);
}

$secretB64 = getenv('P202_SKILL_SIGNING_KEY');
$keyId = getenv('P202_SKILL_SIGNING_KEY_ID');
if (!is_string($secretB64) || trim($secretB64) === '' || !is_string($keyId) || trim($keyId) === '') {
    $fail('P202_SKILL_SIGNING_KEY and P202_SKILL_SIGNING_KEY_ID must both be set');
}
$secret = base64_decode(trim($secretB64), true);
if (!is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    $fail('P202_SKILL_SIGNING_KEY is not a base64 Ed25519 secret key');
}

try {
    $current = SkillBundle::load($options['from']);
    $against = SkillBundle::load($options['against']);
} catch (\RuntimeException $e) {
    $fail($e->getMessage());
}
if (!$current->has($id)) {
    $fail("this tree has no skill named {$id}");
}

$entry = null;
$raw = file_get_contents($options['from'] . '/skills.json');
$data = is_string($raw) ? json_decode($raw, true) : null;
foreach (is_array($data) && is_array($data['skills'] ?? null) ? $data['skills'] : [] as $skill) {
    if (is_array($skill) && ($skill['id'] ?? null) === $id) {
        $entry = $skill;
    }
}
$text = file_get_contents($options['from'] . '/skill-text/' . $id . '.md');
if ($entry === null || !is_string($text)) {
    $fail("cannot read {$id}'s entry and text");
}

$payload = json_encode([
    'format' => SkillUpdate::FORMAT,
    'skill' => $entry,
    'text' => $text,
    'min_prosper202' => $options['min-prosper202'],
    'published_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'notes' => $options['notes'],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$envelope = json_encode([
    'format' => SkillUpdate::FORMAT,
    'key_id' => trim($keyId),
    'payload' => base64_encode($payload),
    'signature' => base64_encode(sodium_crypto_sign_detached(SkillUpdate::FORMAT . "\n" . $payload, $secret)),
], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

$public = base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
$check = (new SkillUpdate([trim($keyId) => $public]))->verify($envelope, $id, $against, $options['min-prosper202']);
if ($check['ok'] === false) {
    $fail('a release shipping ' . $options['against'] . ' would refuse this update: ' . $check['problem']);
}
if (!array_key_exists(trim($keyId), SkillUpdate::TRUSTED_KEYS) || SkillUpdate::TRUSTED_KEYS[trim($keyId)] !== $public) {
    fwrite(STDERR, "sign-skill-update: note: this tree's SkillUpdate::TRUSTED_KEYS does not list {$keyId} with this key's public half, so no install of this tree will accept it\n");
}

// Publish exactly the bytes verified above. Even a trailing newline counts toward the size limit.
if ($options['out'] === null) {
    echo $envelope;
} elseif (file_put_contents($options['out'], $envelope) !== strlen($envelope)) {
    $fail("cannot write {$options['out']}");
} else {
    fwrite(STDERR, "signed {$id} {$entry['version']} -> {$options['out']}\n");
}
