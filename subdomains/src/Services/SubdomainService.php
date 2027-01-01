<?php

namespace Boy132\Subdomains\Services;

use Boy132\Subdomains\Enums\RecordType;
use Boy132\Subdomains\Enums\SRVServiceType;
use Boy132\Subdomains\Models\Subdomain;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class SubdomainService
{
    /**
     * @param  array<mixed>  $data
     *
     * @throws Exception
     */
    public function handle(array $data, ?Subdomain $subdomain = null): Subdomain
    {
        $newSubdomain = true;
        $previousName = null;
        $hasDisplayAsAddress = array_key_exists('display_as_address', $data);
        $desiredDisplayAsAddress = (bool) ($data['display_as_address'] ?? false);

        unset($data['display_as_address']);

        if (is_null($subdomain)) {
            $data['display_as_address'] = false;
            $subdomain = Subdomain::create($data);
        } else {
            $previousName = $subdomain->name;
            $subdomain->update($data);
            $newSubdomain = false;
        }

        $subdomain->refresh();
        $attemptedName = $subdomain->name;

        try {
            $subdomain->upsertOnCloudflare();
        } catch (ConnectionException $exception) {
            if ($newSubdomain) {
                $subdomain->delete();
            } elseif ($attemptedName !== $previousName && $this->shouldRollbackAfterTransportFailure($subdomain, $previousName)) {
                $this->rollbackName($subdomain, $attemptedName, $previousName);
            }

            throw $exception;
        } catch (Exception $exception) {
            if ($newSubdomain) {
                $subdomain->delete();
            } elseif ($attemptedName !== $previousName) {
                $this->rollbackName($subdomain, $attemptedName, $previousName);
            }

            throw $exception;
        }

        if ($hasDisplayAsAddress) {
            $displayAsAddress = $subdomain->record_type === RecordType::SRV && $desiredDisplayAsAddress;

            DB::transaction(function () use ($subdomain, $displayAsAddress): void {
                if ($displayAsAddress) {
                    Subdomain::query()
                        ->where('server_id', $subdomain->server_id)
                        ->whereKeyNot($subdomain->getKey())
                        ->update(['display_as_address' => false]);
                }

                Subdomain::query()
                    ->whereKey($subdomain->getKey())
                    ->update(['display_as_address' => $displayAsAddress]);
            });

            $subdomain->refresh();
        }

        return $subdomain;
    }

    private function rollbackName(Subdomain $subdomain, string $attemptedName, string $previousName): void
    {
        Subdomain::query()
            ->whereKey($subdomain->getKey())
            ->where('name', $attemptedName)
            ->update(['name' => $previousName]);
    }

    private function shouldRollbackAfterTransportFailure(Subdomain $subdomain, string $previousName): bool
    {
        $cloudflareId = $subdomain->cloudflare_id;
        $zoneId = $subdomain->domain->cloudflare_id;

        if (!$cloudflareId || !$zoneId) {
            return false;
        }

        try {
            // @phpstan-ignore staticMethod.notFound
            $response = Http::cloudflare()->get("zones/{$zoneId}/dns_records/{$cloudflareId}");

            if (!$response->successful()) {
                return false;
            }

            $remoteName = strtolower(rtrim((string) ($response->json('result.name') ?? ''), '.'));

            $expectedPrevious = $subdomain->domain->appendPrefix($previousName);
            if ($subdomain->record_type === RecordType::SRV) {
                $srvServiceType = SRVServiceType::fromServer($subdomain->server);
                $expectedPrevious = "{$srvServiceType->value}.{$expectedPrevious}";
            }

            $expectedFqdn = strtolower("{$expectedPrevious}.{$subdomain->domain->name}");

            return $remoteName === $expectedFqdn || $remoteName === strtolower($expectedPrevious);
        } catch (Exception) {
            return false;
        }
    }
}
