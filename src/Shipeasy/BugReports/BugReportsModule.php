<?php

declare(strict_types=1);

namespace Shipeasy\BugReports;

use Shipeasy\Admin\AdminClient;
use Shipeasy\Admin\Generated\Api\OpsApi;
use Shipeasy\Admin\Generated\Model\CreatePublicBugRequest;
use Shipeasy\Admin\Generated\Model\CreatePublicFeatureRequestRequest;
use Shipeasy\Engine;
use Shipeasy\Module;
use Shipeasy\Modules;

/**
 * The bug_reports module: public bug and feature-request intake onto the
 * project's ops queue, with the CLIENT key (`sdk_client_…`, scope
 * `tickets:public_create`). Fetches nothing.
 *
 * ```php
 * Shipeasy\configure($key, null, [
 *     'clientKey' => $_ENV['SHIPEASY_CLIENT_KEY'],
 *     'modules' => [Shipeasy\BugReports\BugReportsModule::class],
 * ]);
 * Shipeasy\createBug(['title' => 'Checkout 500s on Safari', 'priority' => 'high']);
 * ```
 *
 * A thin door to the public intake already in the optional Admin API client
 * ({@see AdminClient}) — no second implementation. That client needs
 * `guzzlehttp/guzzle` (composer `suggest`, not a dependency): constructing this
 * module loads neither; the first intake call does.
 */
class BugReportsModule implements Module
{
    public static function moduleName(): string
    {
        return Modules::BUG_REPORTS;
    }

    public function __construct(protected readonly Engine $engine)
    {
    }

    /**
     * File a bug. $fields are those of CreatePublicBugRequest: `title`
     * (required), `steps_to_reproduce`, `actual_result`, `expected_result`,
     * `priority`, `tags`, `user`, … Returns the CreatePublicTicketResponse.
     * Throws on a transport or validation failure (like the Admin client).
     *
     * @param array<string, mixed> $fields
     */
    public function createBug(array $fields, ?string $clientKey = null): mixed
    {
        return $this->ops($clientKey)->createPublicBug(new CreatePublicBugRequest($fields));
    }

    /**
     * File a feature request. $fields are those of
     * CreatePublicFeatureRequestRequest: `title` (required), `use_case`, …
     *
     * @param array<string, mixed> $fields
     */
    public function createFeatureRequest(array $fields, ?string $clientKey = null): mixed
    {
        return $this->ops($clientKey)->createPublicFeatureRequest(
            new CreatePublicFeatureRequestRequest($fields)
        );
    }

    /** The generated intake api. Protected so a test can stand in a mocked HTTP client. */
    protected function ops(?string $clientKey): OpsApi
    {
        return $this->intake($clientKey)->ops();
    }

    /**
     * The underlying Admin client carrying only the client key — for the raw
     * intake calls (`->ops()->createPublicBug(...)`). $clientKey defaults to
     * the `clientKey` configure() option.
     */
    public function intake(?string $clientKey = null): AdminClient
    {
        if (!class_exists(\GuzzleHttp\Client::class)) {
            throw new \LogicException(
                '[shipeasy] bug reports need guzzlehttp/guzzle, which shipeasy/shipeasy does not install — '
                . 'run: composer require guzzlehttp/guzzle'
            );
        }
        $key = $clientKey ?? (string) ($this->engine->option('clientKey') ?? '');
        return new AdminClient('', null, 'https://shipeasy.ai', $key);
    }
}
