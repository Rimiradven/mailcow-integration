<?php
declare(strict_types=1);

// An isolated harness for changes that occur between the lookup and mailcow write.
namespace OCP {
    interface IUser {}
}
namespace OCA\MailcowIntegration\Service {
    require __DIR__ . '/../mailcow_integration/lib/Service/ConnectionError.php';
    require __DIR__ . '/../mailcow_integration/lib/Service/PersonalMailbox.php';

    final class Endpoint {}
    final class ClientSettings {
        public function load(): array { return ['passwords' => true, 'aliases' => true]; }
    }
    final class ConnectionStore {
        public function load(): array {
            return ['url' => 'https://mail.example.org', 'domain' => 'example.org', 'apiKey' => 'mock'];
        }
    }
    final class Accounts {
        public array $box = ['address' => 'user@example.org', 'owner' => 'owner', 'id' => 'one', 'target' => 'demo',
            'mailbox_created' => 'before', 'sso' => 1, 'revision' => 'A', 'lease_token' => null, 'lease_until' => 0];
        public function get(string $id): array { return $this->box; }
        public function claim(string $id, string $token): bool {
            if ($this->box['lease_token'] !== null) return false;
            $this->box['lease_token'] = $token;
            $this->box['lease_until'] = time() + 180;
            return true;
        }
    }
    final class Lifecycle {
        public int $calls = 0;
        public int $changeOn = -1;
        public function __construct(private Accounts $accounts) {}
        public function personalAccount($user, $config): array { return $this->accounts->box; }
        public function inspect($account): array {
            if (++$this->calls === $this->changeOn) $this->accounts->box['revision'] = 'B';
            return ['status' => 'active', 'issue' => 'ok', 'limit' => 100, 'used' => 50];
        }
        public function finishMailboxEdit($id, $lease, $revision): void { $this->accounts->box['lease_token'] = null; }
    }
    final class MailcowClient {
        public array $passwords = [];
        public bool $tooBroad = false;
        public function personalItems($ep, $key, $address, $alias): array {
            return $alias ? [] : array_values($this->passwords);
        }
        public function addPassword($ep, $key, $address, $name, $password): void {
            $id = count($this->passwords) + 1;
            $this->passwords[$id] = [
                'mailbox' => $address, 'id' => $id, 'name' => $name, 'active' => 1,
                'imap_access' => 1, 'smtp_access' => 1, 'pop3_access' => (int)$this->tooBroad,
                'dav_access' => 0, 'eas_access' => 0, 'sieve_access' => 0,
            ];
        }
    }
    function ensure(bool $ok): void {
        if (!$ok) throw new \RuntimeException('Unexpected personal operation result');
    }
    $user = new class implements \OCP\IUser {};
    $accounts = new Accounts();
    $life = new Lifecycle($accounts);
    $client = new MailcowClient();
    $service = new PersonalMailbox(new ConnectionStore(), new ClientSettings(), $accounts, $life, $client);
    function expectError(string $expected, callable $call): void {
        try {
            $call();
        } catch (ConnectionError $e) {
            ensure($e->getMessage() === $expected);
            return;
        }
        throw new \RuntimeException('Expected ' . $expected);
    }
    $create = fn(string $name) => $service->manage($user, 'passwords', 'create', $name);
    $life->changeOn = 2;
    expectError('account_unavailable', fn() => $create('Interrupted'));
    ensure(!$client->passwords && $accounts->box['lease_token'] === null);
    $client->tooBroad = true;
    expectError('unconfirmed', fn() => $create('Too many protocols'));
    $client->tooBroad = false;
    $life->changeOn = $life->calls + 3;
    $accounts->box['revision'] = 'A';
    expectError('account_unavailable', fn() => $create('Interrupted after write'));
    ensure($accounts->box['lease_token'] === null);
    foreach (range(3, 10) as $n) {
        $response = $create("Phone $n");
        ensure(strlen($response['secret']) > 32);
        ensure(!str_contains(json_encode($service->overview($user)), $response['secret']));
    }
    expectError('limit', fn() => $create('Another device'));
    ensure(count($client->passwords) === 10 && $accounts->box['lease_token'] === null);
    echo "PASS concurrent change, excessive protocol grants, one-time secrets and per-account limit\n";
}
