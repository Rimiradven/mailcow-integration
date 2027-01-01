<?php
declare(strict_types=1);

// Run inside the previous bridge worker. Its keys and queue remain in that container.
require '/worker/Bridge.php';

try {
    $document = stream_get_contents(STDIN, 1048577);
    if ($document === false || strlen($document) > 1048576) {
        throw new UnexpectedValueException();
    }
    $candidates = json_decode($document, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($candidates) || !array_is_list($candidates)) {
        throw new UnexpectedValueException();
    }
    $api = new MailcowApi(trim(file_get_contents('/secrets/api')));
    $bridge = new Bridge(file_get_contents('/secrets/box'), Closure::fromCallable($api));
    $bridge->checkDomain();
    $verified = [];
    foreach ($candidates as $index => $candidate) {
        $address = $candidate['address'] ?? '';
        $owner = $candidate['owner'] ?? '';
        $uid = $candidate['uid'] ?? '';
        if (!is_string($address) || !is_string($owner) || !is_string($uid)
            || preg_match('/\A[a-z0-9_-]+(?:\.[a-z0-9_-]+)*@' . preg_quote(Bridge::DOMAIN, '/') . '\z/', $address) !== 1
            || preg_match('/\A[a-f0-9]{64}\z/', $owner) !== 1) {
            fwrite(STDERR, 'Invalid candidate at row ' . ($index + 1) . PHP_EOL);
            exit(1);
        }
        $box = $api('get/mailbox/' . $address);
        if (($box['username'] ?? null) !== $address || !is_string($box['created'] ?? null) || !$bridge->isLinked($owner, $box)) {
            fwrite(STDERR, 'Unverified binding at row ' . ($index + 1) . PHP_EOL);
            exit(1);
        }
        $verified[] = ['uid' => $uid, 'address' => $address, 'ownerHash' => hash('sha256', $owner), 'created' => $box['created']];
    }
    echo json_encode($verified, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "Could not verify the legacy bindings.\n");
    exit(1);
}
