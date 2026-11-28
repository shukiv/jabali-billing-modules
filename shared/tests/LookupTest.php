<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/JabaliApiClient.php';

/**
 * A client whose GETs answer from a table instead of the network.
 */
final class FakeGetClient extends JabaliApiClient
{
    /** @var array<string, array|JabaliApiException> path+query => response */
    public $responses = [];
    /** @var string[] */
    public $calls = [];

    public function get($path, array $query = [])
    {
        $key = $query === [] ? $path : $path . '?' . http_build_query($query);
        $this->calls[] = $key;
        $resp = $this->responses[$key] ?? ['data' => [], 'total' => 0];
        if ($resp instanceof JabaliApiException) {
            throw $resp;
        }
        return $resp;
    }
}

/**
 * A client whose POSTs answer with a fixed response.
 */
final class FakePostClient extends JabaliApiClient
{
    /** @var array */
    public $response = [];

    public function post($path, ?array $body = null, $idempotent = false)
    {
        return $this->response;
    }
}

final class LookupTest extends TestCase
{
    private const USERS = '/api/v1/automation/users';
    private const PACKAGES = '/api/v1/automation/packages';

    private function client(): FakeGetClient
    {
        return new FakeGetClient('panel.example.com', 'kid', 'secret');
    }

    public function testFindUserAsksForTheUsernameExactly(): void
    {
        $c = $this->client();
        $row = ['id' => '01J0000000000000000000000A', 'username' => 'shop1', 'email' => 'a@example.org'];
        $c->responses[self::USERS . '?username=shop1'] = ['data' => [$row], 'total' => 1];

        $this->assertSame($row, $c->findUser('Shop1'));
        $this->assertSame([self::USERS . '?username=shop1'], $c->calls);
    }

    public function testFindUserOnAPanelWithoutTheFilterStillMatchesExactly(): void
    {
        // An older panel ignores ?username= and returns the list.
        $c = $this->client();
        $list = ['data' => [
            ['id' => '1', 'username' => 'shop10', 'email' => 'x@example.org'],
            ['id' => '2', 'username' => 'shop1', 'email' => 'y@example.org'],
        ]];
        $c->responses[self::USERS . '?username=shop1'] = $list;

        $this->assertSame('2', $c->findUser('shop1')['id']);
    }

    public function testFindUserFallsBackToOneEmailMatch(): void
    {
        $c = $this->client();
        $c->responses[self::USERS] = ['data' => [
            ['id' => '1', 'username' => 'one', 'email' => 'a@example.org'],
            ['id' => '2', 'username' => 'two', 'email' => 'b@example.org'],
            ['id' => '3', 'username' => 'three', 'email' => 'b@example.org'],
        ]];

        $this->assertSame('1', $c->findUser('a@example.org')['id']);
        $this->assertNull($c->findUser('b@example.org'), 'an email on two accounts is ambiguous');
        $this->assertNull($c->findUser('nobody'));
    }

    public function testResolvePackageIdByIdOrName(): void
    {
        $c = $this->client();
        $c->responses[self::PACKAGES] = ['data' => [
            ['id' => '01JPKGSTARTER0000000000000', 'name' => 'Starter'],
            ['id' => '01JPKGPRO00000000000000000', 'name' => 'Pro'],
        ]];

        $this->assertSame('01JPKGPRO00000000000000000', $c->resolvePackageId('01JPKGPRO00000000000000000'));
        $this->assertSame('01JPKGSTARTER0000000000000', $c->resolvePackageId(' starter '));
    }

    public function testResolvePackageIdRefusesAnUnknownOrAmbiguousName(): void
    {
        $c = $this->client();
        $c->responses[self::PACKAGES] = ['data' => [
            ['id' => 'a', 'name' => 'Pro'],
            ['id' => 'b', 'name' => 'pro'],
        ]];

        try {
            $c->resolvePackageId('Gold');
            $this->fail('an unknown name resolved');
        } catch (JabaliApiException $e) {
            $this->assertSame('not_found', $e->getErrorCode());
            $this->assertStringContainsString('Pro', $e->getMessage());
        }
        try {
            $c->resolvePackageId('PRO');
            $this->fail('an ambiguous name resolved');
        } catch (JabaliApiException $e) {
            $this->assertSame('conflict', $e->getErrorCode());
        }
        try {
            $c->resolvePackageId('');
            $this->fail('an empty package resolved');
        } catch (JabaliApiException $e) {
            $this->assertSame('not_found', $e->getErrorCode());
        }
    }

    public function testResolvePackageIdWithoutTheScopeKeepsTheValue(): void
    {
        $c = $this->client();
        $c->responses[self::PACKAGES] = new JabaliApiException('denied', 403, 'scope_denied');

        $this->assertSame('Starter', $c->resolvePackageId('Starter'));
    }

    public function testCreateUserRefusesAnExistingAccount(): void
    {
        // An older panel answers a matching username and email with the
        // existing account; an order must never get it.
        $c = new FakePostClient('panel.example.com', 'kid', 'secret');
        $c->response = ['ok' => true, 'status' => 'exists', 'user_id' => '01J0000000000000000000000A'];
        try {
            $c->createUser('a@example.org', 'longenough1', 'shop1');
            $this->fail('expected a conflict');
        } catch (JabaliApiException $e) {
            $this->assertSame(409, $e->getHttpStatus());
            $this->assertSame('conflict', $e->getErrorCode());
        }
    }

    public function testCreateUserReturnsACreatedAccount(): void
    {
        $c = new FakePostClient('panel.example.com', 'kid', 'secret');
        $c->response = ['ok' => true, 'status' => 'created', 'user_id' => '01J0000000000000000000000A'];
        $this->assertSame('01J0000000000000000000000A', $c->createUser('a@example.org', 'longenough1', 'shop1')['user_id']);
    }
}
