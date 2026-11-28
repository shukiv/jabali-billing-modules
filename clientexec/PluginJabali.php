<?php

/**
 * Jabali Panel server plugin for ClientExec.
 *
 * Install as plugins/server/jabali/ (this file plus lib/). Talks to the
 * panel's HMAC-signed Automation API through the shared client; no panel
 * admin password is stored in ClientExec. Written for PHP 7.4+.
 */

require_once 'modules/admin/models/ServerPlugin.php';
require_once __DIR__ . '/lib/JabaliApiException.php';
require_once __DIR__ . '/lib/JabaliApiClient.php';

class PluginJabali extends ServerPlugin
{
    /** Panel username rule (panel-api validUsername). */
    const USERNAME_RE = '/^[a-z_][a-z0-9_-]{0,31}$/';
    /** Panel ids are 26-char ULIDs; anything else never reaches a URL path. */
    const ULID_RE = '/^[0-9A-Za-z]{26}$/';
    const MIN_PASSWORD = 10;
    /** UserPackage custom field holding the panel account's ULID. */
    const ID_FIELD = 'Server Acct Properties';

    public $features = [
        'packageName' => true,
        'testConnection' => true,
        'showNameservers' => false,
        'directlink' => true,
        'upgrades' => true,
    ];

    /** @var JabaliApiClient|null */
    private $api;

    public function getVariables()
    {
        return [
            'Name' => [
                'type' => 'hidden',
                'description' => 'Used by CE to show plugin',
                'value' => 'Jabali Panel',
            ],
            'Description' => [
                'type' => 'hidden',
                'description' => 'Description viewable by admin in server settings',
                'value' => 'Jabali Panel hosting accounts through the Automation API',
            ],
            'Token ID' => [
                'type' => 'text',
                'description' => 'Automation token ID (Jabali Panel: Server API Access)',
                'value' => '',
            ],
            'Token Secret' => [
                'type' => 'password',
                'description' => 'Automation token secret',
                'value' => '',
                'encryptable' => true,
            ],
            'Port' => [
                'type' => 'text',
                'description' => 'Panel port: 8443, or 443 when the panel serves the API there',
                'value' => '8443',
            ],
            'Actions' => [
                'type' => 'hidden',
                'description' => 'Current actions that are active for this plugin per server',
                'value' => 'Create,Delete,Suspend,UnSuspend',
            ],
            'Registered Actions For Customer' => [
                'type' => 'hidden',
                'description' => 'Current actions that are active for this plugin per server for customers',
                'value' => '',
            ],
            'package_addons' => [
                'type' => 'hidden',
                'description' => 'Supported signup addons variables',
                'value' => [],
            ],
            'package_vars' => [
                'type' => 'hidden',
                'description' => 'Whether package settings are set',
                'value' => '0',
            ],
        ];
    }

    /**
     * Cleans the signup username into the panel's format. With noError the
     * cleaned name is returned as-is; otherwise problems throw.
     */
    public function validateCredentials($args)
    {
        $username = strtolower(trim((string)($args['package']['username'] ?? '')));
        $username = preg_replace('/[^a-z0-9_-]/', '', $username);
        $username = substr(preg_replace('/^[0-9-]+/', '', $username), 0, 32);

        if (isset($args['noError'])) {
            return $username;
        }
        if (!preg_match(self::USERNAME_RE, $username)) {
            throw new CE_Exception('The username is not valid on Jabali Panel: use lowercase letters, digits, "_" or "-", up to 32 characters, starting with a letter.');
        }
        if (strlen((string)($args['package']['password'] ?? '')) < self::MIN_PASSWORD) {
            throw new CE_Exception('Jabali Panel needs passwords of at least 10 characters.');
        }
        return $username;
    }

    public function doCreate($args)
    {
        $userPackage = new UserPackage($args['userPackageId']);
        $this->create($this->buildParams($userPackage));
        return 'Jabali account has been created.';
    }

    public function doUpdate($args)
    {
        $userPackage = new UserPackage($args['userPackageId']);
        $this->update($this->buildParams($userPackage, $args));
        return 'Jabali account has been updated.';
    }

    public function doDelete($args)
    {
        $userPackage = new UserPackage($args['userPackageId']);
        $this->delete($this->buildParams($userPackage));
        return 'Jabali account has been deleted.';
    }

    public function doSuspend($args)
    {
        $userPackage = new UserPackage($args['userPackageId']);
        $this->suspend($this->buildParams($userPackage));
        return 'Jabali account has been suspended.';
    }

    public function doUnSuspend($args)
    {
        $userPackage = new UserPackage($args['userPackageId']);
        $this->unsuspend($this->buildParams($userPackage));
        return 'Jabali account has been unsuspended.';
    }

    public function create($args)
    {
        $username = (string)($args['package']['username'] ?? '');
        if (!preg_match(self::USERNAME_RE, $username)) {
            throw new CE_Exception('The username "' . $username . '" is not valid on Jabali Panel: use lowercase letters, digits, "_" or "-", up to 32 characters, starting with a letter.');
        }
        $password = (string)($args['package']['password'] ?? '');
        if (strlen($password) < self::MIN_PASSWORD) {
            throw new CE_Exception('Jabali Panel needs passwords of at least 10 characters.');
        }
        $email = trim((string)($args['customer']['email'] ?? ''));
        if ($email === '') {
            throw new CE_Exception('The client has no email address; Jabali Panel needs one.');
        }
        $packageRef = trim((string)($args['package']['name_on_server'] ?? ''));
        if ($packageRef === '') {
            throw new CE_Exception("This package is not configured properly: set 'Package Name on Server' to the Jabali package's name or id.");
        }

        $userPackage = new UserPackage($args['package']['id']);
        if ($this->storedId($userPackage) !== '') {
            throw new CE_Exception('This package already has a Jabali account.');
        }

        $this->call(function () use ($args, $userPackage, $username, $password, $email, $packageRef) {
            $api = $this->api($args);
            $this->requireCapability($api, 'users.create', 'create accounts');
            // A package only ever gets a new account, never an existing one.
            $taken = $api->findUser($username);
            if ($taken !== null && strcasecmp((string)($taken['username'] ?? ''), $username) === 0) {
                throw new CE_Exception('The username "' . $username . '" is already taken on Jabali Panel.');
            }
            $packageId = $api->resolvePackageId($packageRef);
            $resp = $api->createUser($email, $password, $username, $packageId, (string)($args['package']['domain_name'] ?? ''));
            $userId = (string)($resp['user_id'] ?? '');
            if (!preg_match(self::ULID_RE, $userId) || ($resp['status'] ?? '') !== 'created') {
                throw new CE_Exception('Jabali Panel did not create a new account. Check that the panel is up to date.');
            }
            $userPackage->setCustomField(self::ID_FIELD, $userId);
            if (!empty($resp['domain_warning'])) {
                CE_Lib::log(4, 'plugin_jabali: account ' . $username . ' created, domain not added: ' . $resp['domain_warning']);
            }
        });
    }

    public function update($args)
    {
        $this->call(function () use ($args) {
            $api = $this->api($args);
            foreach ((array)($args['changes'] ?? []) as $key => $value) {
                switch ($key) {
                    case 'password':
                        if (strlen((string)$value) < self::MIN_PASSWORD) {
                            throw new CE_Exception('Jabali Panel needs passwords of at least 10 characters.');
                        }
                        $this->requireCapability($api, 'users.password', 'change passwords');
                        $api->setUserPassword($this->userId($args), (string)$value);
                        break;
                    case 'package':
                        $this->requireCapability($api, 'users.package', 'change packages');
                        $packageRef = trim((string)($args['package']['name_on_server'] ?? ''));
                        if ($packageRef === '') {
                            throw new CE_Exception("The new package has no 'Package Name on Server'.");
                        }
                        $api->setUserPackage($this->userId($args), $api->resolvePackageId($packageRef));
                        break;
                    case 'username':
                    case 'domain':
                    case 'ip':
                        throw new CE_Exception('Jabali Panel does not support changing the ' . $key . ' of an account from ClientExec.');
                }
            }
        });
    }

    public function delete($args)
    {
        $this->call(function () use ($args) {
            $api = $this->api($args);
            $this->requireCapability($api, 'users.delete', 'delete accounts');
            $api->deleteUser($this->userId($args), true, false);
            (new UserPackage($args['package']['id']))->setCustomField(self::ID_FIELD, '');
        });
    }

    public function suspend($args)
    {
        $this->call(function () use ($args) {
            $this->api($args)->disableUser($this->userId($args));
        });
    }

    public function unsuspend($args)
    {
        $this->call(function () use ($args) {
            $this->api($args)->enableUser($this->userId($args));
        });
    }

    public function testConnection($args)
    {
        $this->call(function () use ($args) {
            $api = $this->api($args);
            $api->status();
            $missing = [];
            foreach (['users.create', 'users.delete', 'users.password', 'users.package'] as $cap) {
                if (!$api->hasCapability($cap)) {
                    $missing[] = $cap;
                }
            }
            if ($missing !== []) {
                throw new CE_Exception('Connected, but the token cannot: ' . implode(', ', $missing) . '. Mint it with read:status, read:users, read:packages, write:users, write:domains and delete:users.');
            }
        });
    }

    public function getAvailableActions($userPackage)
    {
        $args = $this->buildParams($userPackage);
        try {
            $row = $this->api($args)->findUserById($this->userId($args));
        } catch (Exception $e) {
            return ['Create'];
        }
        return ['Delete', empty($row['suspended']) ? 'Suspend' : 'UnSuspend'];
    }

    public function getDirectLink($userPackage, $getRealLink = true, $fromAdmin = false, $isReseller = false)
    {
        $linkText = $this->user->lang('Login to Jabali Panel');
        if ($fromAdmin) {
            return ['cmd' => 'panellogin', 'label' => $linkText];
        }
        if (!$getRealLink) {
            return [
                'fa' => 'fa fa-user fa-fw',
                'link' => 'index.php?fuse=clients&controller=products&action=openpackagedirectlink&packageId=' . $userPackage->getId() . '&sessionHash=' . CE_Lib::getSessionHash(),
                'text' => $linkText,
                'form' => '',
            ];
        }
        $args = $this->buildParams($userPackage);
        $url = '';
        $this->call(function () use ($args, &$url) {
            $api = $this->api($args);
            $this->requireCapability($api, 'users.login_token', 'single sign-on');
            $resp = $api->mintLoginToken($this->userId($args), $_SERVER['REMOTE_ADDR'] ?? null);
            $url = (string)($resp['url'] ?? '');
        });
        if (strpos($url, 'https://') !== 0) {
            throw new CE_Exception('Jabali Panel did not return a login link.');
        }
        return ['fa' => 'fa fa-user fa-fw', 'link' => $url, 'text' => $linkText, 'form' => ''];
    }

    public function dopanellogin($args)
    {
        $response = $this->getDirectLink(new UserPackage($args['userPackageId']));
        return $response['link'];
    }

    /**
     * The panel account for this package: the ULID stored at creation. A
     * package without one (created before this plugin, or by hand) is
     * matched by username, only while the account's email is the client's,
     * and the ULID is then stored.
     */
    private function userId(array $args): string
    {
        $userPackage = new UserPackage($args['package']['id']);
        $stored = $this->storedId($userPackage);
        if ($stored !== '') {
            return $stored;
        }

        $username = (string)($args['package']['username'] ?? '');
        $row = $username !== '' ? $this->api($args)->findUser($username) : null;
        if ($row === null || strcasecmp((string)($row['username'] ?? ''), $username) !== 0
            || !preg_match(self::ULID_RE, (string)($row['id'] ?? ''))) {
            throw new CE_Exception('Jabali Panel has no account with the username "' . $username . '".');
        }
        if (!empty($row['is_admin'])) {
            throw new CE_Exception('The Jabali account "' . $username . '" is an administrator; the billing plugin does not manage it.');
        }
        $email = trim((string)($args['customer']['email'] ?? ''));
        if ($email === '' || strcasecmp(trim((string)($row['email'] ?? '')), $email) !== 0) {
            throw new CE_Exception('The Jabali account "' . $username . '" has a different email than this client, so the plugin will not change it. Fix the email, or put the account id in the package\'s "' . self::ID_FIELD . '" field.');
        }
        $userPackage->setCustomField(self::ID_FIELD, (string)$row['id']);
        return (string)$row['id'];
    }

    private function storedId(UserPackage $userPackage): string
    {
        $id = trim((string)$userPackage->getCustomField(self::ID_FIELD));
        if ($id !== '' && !preg_match(self::ULID_RE, $id)) {
            throw new CE_Exception('The package\'s "' . self::ID_FIELD . '" field does not hold a Jabali account id.');
        }
        return $id;
    }

    private function api(array $args): JabaliApiClient
    {
        if ($this->api === null) {
            $vars = $args['server']['variables'] ?? [];
            $host = trim((string)($vars['ServerHostName'] ?? ''));
            $tokenId = trim((string)($vars['plugin_jabali_Token_ID'] ?? ''));
            $secret = trim((string)($vars['plugin_jabali_Token_Secret'] ?? ''));
            if ($host === '' || $tokenId === '' || $secret === '') {
                throw new CE_Exception('Missing server settings: fill in the hostname, Token ID and Token Secret.');
            }
            $port = (int)($vars['plugin_jabali_Port'] ?? 0);
            $this->api = new JabaliApiClient(
                $host . ':' . ($port > 0 && $port < 65536 ? $port : 8443),
                $tokenId,
                $secret,
                ['logger' => static function ($msg) {
                    CE_Lib::log(4, 'plugin_jabali: ' . $msg);
                }]
            );
        }
        return $this->api;
    }

    private function requireCapability(JabaliApiClient $api, string $capability, string $what): void
    {
        if (!$api->hasCapability($capability)) {
            throw new CE_Exception('This Jabali Panel or token cannot ' . $what . ' (missing "' . $capability . '"). Update the panel or mint the token with the needed scopes.');
        }
    }

    /** Runs $fn, turning API errors into ClientExec errors. */
    private function call(callable $fn): void
    {
        try {
            $fn();
        } catch (JabaliApiException $e) {
            CE_Lib::log(4, 'plugin_jabali: ' . $e->getMessage());
            throw new CE_Exception('Jabali Panel: ' . $e->getMessage());
        }
    }
}
