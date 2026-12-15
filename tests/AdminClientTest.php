<?php

declare(strict_types=1);

namespace Shipeasy\Tests;

use PHPUnit\Framework\TestCase;
use Shipeasy\Admin\AdminClient;

/**
 * Exercises the optional Admin API client. The generated client needs
 * `guzzlehttp/guzzle`, which the base SDK does not require — when it is absent
 * every test self-skips so the suite stays green and the gap is reported as
 * UNVERIFIED. Constructing the client touches no network.
 */
final class AdminClientTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(\GuzzleHttp\Client::class)) {
            $this->markTestSkipped('guzzlehttp/guzzle not installed — admin client is UNVERIFIED.');
        }
    }

    public function testConstructsAndWiresAuthAndHost(): void
    {
        $admin = new AdminClient('sdk_admin_test', 'proj_123', 'http://localhost:3000');
        $config = $admin->configuration();
        $this->assertSame('sdk_admin_test', $config->getAccessToken());
        $this->assertSame('http://localhost:3000', $config->getHost());
    }

    public function testExposesResourceGroups(): void
    {
        $admin = new AdminClient('sdk_admin_test', 'proj_123');
        // The three groups of the lean admin surface. Exhaustive on purpose: a
        // change to the SDK spec that adds or drops a group must move this list too.
        $this->assertInstanceOf(\Shipeasy\Admin\Generated\Api\FlagsApi::class, $admin->flags());
        $this->assertInstanceOf(\Shipeasy\Admin\Generated\Api\KillswitchApi::class, $admin->killswitch());
        $this->assertInstanceOf(\Shipeasy\Admin\Generated\Api\OpsApi::class, $admin->ops());
        $this->assertFalse(method_exists($admin, 'comments'));
        // Lazily constructed but cached: same instance on repeat access.
        $this->assertSame($admin->flags(), $admin->flags());
    }

    public function testCarriesTheSevenContractOperations(): void
    {
        $admin = new AdminClient('sdk_admin_test', 'proj_123');
        $this->assertTrue(method_exists($admin->ops(), 'createPublicBug'));
        $this->assertTrue(method_exists($admin->ops(), 'createPublicFeatureRequest'));
        $this->assertTrue(method_exists($admin->killswitch(), 'toggleKillswitch'));
        foreach (['getGateWhitelist', 'setGateWhitelist', 'addToGateWhitelist', 'removeFromGateWhitelist'] as $op) {
            $this->assertTrue(method_exists($admin->flags(), $op), $op);
        }
    }

    public function testClientKeyWiresThePublicIntakeScheme(): void
    {
        // The two public ticket ops authenticate with a CLIENT key (X-SDK-Key)
        // on the edge worker, not the admin bearer.
        $plain = new AdminClient('sdk_admin_test');
        $this->assertNull($plain->configuration()->getApiKey('clientSdkKey'));

        $scoped = new AdminClient('sdk_admin_test', null, 'https://shipeasy.ai', 'sdk_client_test');
        $this->assertSame('sdk_client_test', $scoped->configuration()->getApiKey('clientSdkKey'));
        // The generated ops api reads it under the header name — without this
        // the public intake went out with no X-SDK-Key at all.
        $this->assertSame('sdk_client_test', $scoped->configuration()->getApiKeyWithPrefix('X-SDK-Key'));
        $this->assertNull($plain->configuration()->getApiKeyWithPrefix('X-SDK-Key'));
    }

    public function testPublicTicketCarriesTagNames(): void
    {
        // Tags go out as plain names; the server matches each case-insensitively
        // against the project's existing tags and creates the ones it lacks.
        $bug = new \Shipeasy\Admin\Generated\Model\CreatePublicBugRequest([
            'title' => 'Checkout 500',
            'tags' => ['ios', 'Checkout'],
        ]);
        $this->assertSame(['ios', 'Checkout'], json_decode((string) $bug, true)['tags']);
        $this->assertTrue($bug->valid());

        $tooMany = new \Shipeasy\Admin\Generated\Model\CreatePublicBugRequest([
            'title' => 'x',
            'tags' => array_map(fn ($i) => "t$i", range(1, 51)),
        ]);
        $this->assertFalse($tooMany->valid());
    }

    public function testDefaultHostIsProduction(): void
    {
        $admin = new AdminClient('sdk_admin_test');
        $this->assertSame('https://shipeasy.ai', $admin->configuration()->getHost());
    }
}
