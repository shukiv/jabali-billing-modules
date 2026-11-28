<?php
/**
 * Jabali Panel server manager for FOSSBilling.
 *
 * Install: copy this file and the Jabali/ folder next to it into FOSSBilling's
 * library/Server/Manager/ directory, then add a server with the "Jabali Panel"
 * manager (System → Hosting plans and servers → New server).
 *
 * Server fields:
 *   Hostname           → the panel hostname (panel.example.com)
 *   Port               → 8443, or 443 when the panel serves its API on :443
 *   Automation token ID → the token's id; Token secret → its secret
 *
 * A hosting plan maps to the Jabali package with the same name, or to the
 * package named (or id) in the plan's custom value "jabali_package".
 *
 * FOSSBilling keeps no per-account data a module can write, so an order finds
 * its panel account by username, and the module only acts on it while the
 * account's email is the client's (docs/API-CONTRACT.md §4).
 *
 * Works with FOSSBilling 0.8.9 and later.
 */

require_once __DIR__ . '/Jabali/JabaliApiClient.php';

class Server_Manager_Jabali extends Server_Manager
{
    /** Panel username rule (userops): what create accepts. */
    private const USERNAME_RE = '/^[a-z_][a-z0-9_-]{0,31}$/';
    /** Panel password minimum. */
    private const MIN_PASSWORD = 10;

    /** @var JabaliApiClient|null */
    private $api;

    public static function getForm(): array
    {
        return [
            'label' => 'Jabali Panel',
            'form' => [
                'credentials' => [
                    'fields' => [
                        [
                            'name' => 'username',
                            'type' => 'text',
                            'label' => 'Automation token ID',
                            'placeholder' => 'The token ID from Jabali Panel → Automation',
                            'required' => true,
                        ],
                        [
                            'name' => 'accesshash',
                            'type' => 'text',
                            'label' => 'Token secret',
                            'placeholder' => 'Shown once when the token is minted',
                            'required' => true,
                            'secret' => true,
                        ],
                    ],
                ],
            ],
        ];
    }

    protected function init(): void
    {
        if (trim((string)($this->_config['host'] ?? '')) === '') {
            throw new Server_Exception('The Jabali Panel hostname is missing. Set it in the server settings.');
        }
    }

    /**
     * Panel usernames are lowercase and start with a letter.
     */
    public function generateUsername(string $domain)
    {
        $base = strtolower((string)preg_replace('/[^a-z0-9]/i', '', explode('.', $domain)[0] ?? ''));
        $prefix = strtolower((string)preg_replace('/[^a-z0-9]/i', '', (string)($this->_config['config']['userprefix'] ?? '')));
        $name = ltrim($prefix . $base, '0123456789');
        if (strlen($name) < 3) {
            $name .= substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 3);
        }
        // A random tail, so a freed username is unlikely to be generated again.
        $tail = '';
        for ($i = 0; $i < 4; $i++) {
            $tail .= 'abcdefghijklmnopqrstuvwxyz0123456789'[random_int(0, 35)];
        }
        return substr($name, 0, 12) . $tail;
    }

    public function getPasswordLength(): int
    {
        return max(16, parent::getPasswordLength());
    }

    public function getLoginUrl(?Server_Account $account = null)
    {
        $plain = JabaliApiClient::panelUrl($this->_config['host'], $this->port());
        if ($account === null) {
            return $plain;
        }
        // The client clicked "Login to Control Panel": a one-time login link.
        try {
            if (!$this->api()->hasCapability('users.login_token')) {
                return $plain;
            }
            $resp = $this->api()->mintLoginToken($this->userId($account), $_SERVER['REMOTE_ADDR'] ?? null);
            $url = (string)($resp['url'] ?? '');
            return $url !== '' ? $url : $plain;
        } catch (Throwable $e) {
            $this->getLog()->info('Jabali single sign-on failed, using the panel login page: ' . $e->getMessage());
            return $plain;
        }
    }

    public function getResellerLoginUrl(?Server_Account $account = null)
    {
        return $this->getLoginUrl($account);
    }

    public function testConnection()
    {
        $this->call(function () {
            $this->api()->status();
            $missing = array_values(array_diff(
                ['users.create', 'users.delete', 'users.password', 'users.package'],
                $this->api()->capabilities()
            ));
            if ($missing !== []) {
                throw new Server_Exception(
                    'Connected, but the token cannot :actions. Mint it with read:status, read:users, read:packages, write:users, write:domains and delete:users.',
                    [':actions' => implode(', ', $missing)]
                );
            }
        });
        return true;
    }

    public function createAccount(Server_Account $account)
    {
        $username = (string)$account->getUsername();
        if (!preg_match(self::USERNAME_RE, $username)) {
            throw new Server_Exception(
                'The username ":user" is not valid on Jabali Panel: use lowercase letters, digits, "_" or "-", up to 32 characters, starting with a letter.',
                [':user' => $username]
            );
        }
        $password = (string)$account->getPassword();
        if (strlen($password) < self::MIN_PASSWORD) {
            throw new Server_Exception('Jabali Panel needs passwords of at least 10 characters.');
        }
        $email = $this->clientEmail($account);
        if ($email === '') {
            throw new Server_Exception('The client has no email address; Jabali Panel needs one.');
        }

        $this->call(function () use ($account, $username, $password, $email) {
            $this->requireCapability('users.create', 'create accounts');
            // An order only ever gets a new account, never an existing one,
            // whatever email the client has set.
            $taken = $this->api()->findUser($username);
            if ($taken !== null && strcasecmp((string)($taken['username'] ?? ''), $username) === 0) {
                throw new Server_Exception('The username ":user" is already taken on Jabali Panel.', [':user' => $username]);
            }
            $packageId = $this->api()->resolvePackageId($this->packageRef($account->getPackage()));
            $resp = $this->api()->createUser($email, $password, $username, $packageId, (string)$account->getDomain());
            if (empty($resp['user_id'])) {
                throw new Server_Exception('Jabali Panel did not return the new account. Check that the panel is up to date.');
            }
            $this->getLog()->info('Created Jabali account ' . $username . ' (' . $resp['user_id'] . ')');
        });
        return true;
    }

    public function synchronizeAccount(Server_Account $account)
    {
        // FOSSBilling only takes the username and IP back, and neither changes
        // on the panel.
        return clone $account;
    }

    public function suspendAccount(Server_Account $account)
    {
        $this->call(function () use ($account) {
            $this->api()->disableUser($this->userId($account));
        });
        return true;
    }

    public function unsuspendAccount(Server_Account $account)
    {
        $this->call(function () use ($account) {
            $this->api()->enableUser($this->userId($account));
        });
        return true;
    }

    public function cancelAccount(Server_Account $account)
    {
        $this->call(function () use ($account) {
            $this->requireCapability('users.delete', 'delete accounts');
            $this->api()->deleteUser($this->userId($account), true, false);
        });
        return true;
    }

    public function changeAccountPassword(Server_Account $account, string $newPassword)
    {
        if (strlen($newPassword) < self::MIN_PASSWORD) {
            throw new Server_Exception('Jabali Panel needs passwords of at least 10 characters.');
        }
        $this->call(function () use ($account, $newPassword) {
            $this->requireCapability('users.password', 'change passwords');
            $this->api()->setUserPassword($this->userId($account), $newPassword);
        });
        return true;
    }

    public function changeAccountPackage(Server_Account $account, Server_Package $package)
    {
        $this->call(function () use ($account, $package) {
            $this->requireCapability('users.package', 'change packages');
            $packageId = $this->api()->resolvePackageId($this->packageRef($package));
            $this->api()->setUserPackage($this->userId($account), $packageId);
        });
        return true;
    }

    public function changeAccountUsername(Server_Account $account, string $newUsername)
    {
        throw new Server_Exception('Jabali Panel does not change usernames from the billing system.');
    }

    public function changeAccountDomain(Server_Account $account, string $newDomain)
    {
        throw new Server_Exception('Jabali Panel does not change the account domain from the billing system. Add the domain in the panel.');
    }

    public function changeAccountIp(Server_Account $account, string $newIp)
    {
        throw new Server_Exception('Jabali Panel does not change account IPs from the billing system.');
    }

    // ---------------------------------------------------------------------

    private function api(): JabaliApiClient
    {
        if ($this->api === null) {
            $this->api = new JabaliApiClient(
                $this->_config['host'] . ':' . $this->port(),
                (string)($this->_config['username'] ?? ''),
                (string)($this->_config['accesshash'] ?? ''),
                ['logger' => function ($msg) {
                    $this->getLog()->info($msg);
                }]
            );
        }
        return $this->api;
    }

    private function port(): int
    {
        $port = (int)($this->_config['port'] ?? 0);
        return $port > 0 ? $port : 8443;
    }

    /**
     * Runs a panel call and reports its failure the way FOSSBilling shows it.
     */
    private function call(callable $fn)
    {
        try {
            return $fn();
        } catch (JabaliApiException $e) {
            throw new Server_Exception('Jabali Panel: :error', [':error' => $e->getMessage()]);
        }
    }

    private function requireCapability(string $capability, string $what): void
    {
        if (!$this->api()->hasCapability($capability)) {
            throw new Server_Exception(
                'This Jabali Panel or its token cannot :what (missing ":cap"). Update the panel or mint the token with the scopes in the module README.',
                [':what' => $what, ':cap' => $capability]
            );
        }
    }

    private function clientEmail(Server_Account $account): string
    {
        $client = $account->getClient();
        return $client !== null ? trim((string)$client->getEmail()) : '';
    }

    /**
     * The panel account this order manages: the account with the order's
     * username, and only while its email is the client's. A username freed
     * on the panel and taken by someone else must not be suspended, renamed
     * or deleted through an old order.
     */
    private function userId(Server_Account $account): string
    {
        $username = (string)$account->getUsername();
        $row = $username !== '' ? $this->api()->findUser($username) : null;
        if ($row === null || empty($row['id']) || strcasecmp((string)($row['username'] ?? ''), $username) !== 0) {
            throw new Server_Exception('Jabali Panel has no account with the username ":user".', [':user' => $username]);
        }
        if (!empty($row['is_admin'])) {
            throw new Server_Exception('The Jabali account ":user" is an administrator; the billing module does not manage it.', [':user' => $username]);
        }
        $email = $this->clientEmail($account);
        if ($email === '' || strcasecmp(trim((string)($row['email'] ?? '')), $email) !== 0) {
            throw new Server_Exception(
                'The Jabali account ":user" has a different email than this client, so the module will not change it. If the client changed their email, change it in the panel too.',
                [':user' => $username]
            );
        }
        return (string)$row['id'];
    }

    private function packageRef(Server_Package $package): string
    {
        $custom = trim((string)$package->getCustomValue('jabali_package'));
        return $custom !== '' ? $custom : trim((string)$package->getName());
    }
}
