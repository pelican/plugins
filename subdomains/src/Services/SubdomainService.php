<?php

namespace Boy132\Subdomains\Services;

use Boy132\Subdomains\Enums\RecordType;
use Boy132\Subdomains\Models\Subdomain;
use Exception;
use Illuminate\Support\Facades\DB;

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
        } catch (Exception $exception) {
            if ($newSubdomain) {
                $subdomain->delete();
            } elseif ($attemptedName !== $previousName) {
                Subdomain::query()
                    ->whereKey($subdomain->getKey())
                    ->where('name', $attemptedName)
                    ->update(['name' => $previousName]);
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
}
