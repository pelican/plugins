<?php

namespace Boy132\Subdomains\Filament\Server\Widgets;

use App\Filament\Server\Components\SmallStatBlock;
use App\Filament\Server\Widgets\ServerOverview;
use Boy132\Subdomains\Enums\RecordType;
use Boy132\Subdomains\Models\Subdomain;

class SubdomainsServerOverview extends ServerOverview
{
    protected function getStats(): array
    {
        $stats = parent::getStats();

        if (! config('subdomains.display_srv_address', false) || ! $this->server) {
            return $stats;
        }

        /** @var Subdomain|null $srvSubdomain */
        $srvSubdomain = Subdomain::query()
            ->with('domain')
            ->where('server_id', $this->server->id)
            ->where('record_type', RecordType::SRV)
            ->orderBy('id')
            ->first();

        if (! $srvSubdomain) {
            return $stats;
        }

        $addressLabel = trans('server/console.labels.address');

        foreach ($stats as $index => $stat) {
            if ($stat->getLabel() === $addressLabel) {
                $stats[$index] = SmallStatBlock::make($addressLabel, $srvSubdomain->getLabel())
                    ->copyable();
                break;
            }
        }

        return $stats;
    }
}
