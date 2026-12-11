<?php

namespace Boy132\UserCreatableServers\Models;

use App\Exceptions\Service\Deployment\NoViableAllocationException;
use App\Exceptions\Service\Deployment\NoViableNodeException;
use App\Models\Allocation;
use App\Models\Egg;
use App\Models\EggVariable;
use App\Models\Server;
use App\Models\User;
use App\Services\Deployment\AllocationSelectionService;
use App\Services\Deployment\FindViableNodesService;
use App\Services\Servers\ServerCreationService;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property User $user
 * @property int $user_id
 * @property int $cpu
 * @property int $memory
 * @property int $disk
 * @property ?int $server_limit
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class UserResourceLimits extends Model
{
    protected $fillable = [
        'user_id',
        'cpu',
        'memory',
        'disk',
        'server_limit',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getCpuLeft(): ?int
    {
        if ($this->cpu > 0) {
            $sum_cpu = $this->user->servers->sum('cpu');

            return (int) max(0, $this->cpu - $sum_cpu);
        }

        return null;
    }

    public function getMemoryLeft(): ?int
    {
        if ($this->memory > 0) {
            $sum_memory = $this->user->servers->sum('memory');

            return (int) max(0, $this->memory - $sum_memory);
        }

        return null;
    }

    public function getDiskLeft(): ?int
    {
        if ($this->disk > 0) {
            $sum_disk = $this->user->servers->sum('disk');

            return (int) max(0, $this->disk - $sum_disk);
        }

        return null;
    }

    public function canCreateServer(int $cpu, int $memory, int $disk): bool
    {
        if ($this->server_limit && $this->user->servers->count() >= $this->server_limit) {
            return false;
        }

        if ($this->cpu > 0) {
            if ($cpu <= 0) {
                return false;
            }

            $sum_cpu = $this->user->servers->sum('cpu');
            if ($sum_cpu + $cpu > $this->cpu) {
                return false;
            }
        }

        if ($this->memory > 0) {
            if ($memory <= 0) {
                return false;
            }

            $sum_memory = $this->user->servers->sum('memory');
            if ($sum_memory + $memory > $this->memory) {
                return false;
            }
        }

        if ($this->disk > 0) {
            if ($disk <= 0) {
                return false;
            }

            $sum_disk = $this->user->servers->sum('disk');
            if ($sum_disk + $disk > $this->disk) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $variables */
    public function createServer(string $name, int|Egg $egg, int $cpu, int $memory, int $disk, array $variables = []): Server|false
    {
        if ($this->canCreateServer($cpu, $memory, $disk)) {
            if (!$egg instanceof Egg) {
                $egg = Egg::findOrFail($egg);
            }

            // Pick allocations before creation so port variables reach the
            // install environment instead of being filled in afterwards.
            /** @var ServerCreationService $service */
            $service = app(ServerCreationService::class);

            $server = null;
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $targets = $this->fillablePortVariables($egg, $variables);
                $selection = $this->selectAllocations($cpu, $memory, $disk, count($targets));

                $environment = [];
                foreach ($egg->variables as $variable) {
                    $environment[$variable->env_variable] = $variables[$variable->env_variable] ?? $variable->default_value;
                }
                foreach ($targets as $index => $variable) {
                    if (!isset($selection['spares'][$index])) {
                        break;
                    }
                    $environment[$variable->env_variable] = (string) $selection['spares'][$index]->port;
                }

                $data = [
                    'name' => $name,
                    'owner_id' => $this->user_id,
                    'egg_id' => $egg->id,
                    'cpu' => $cpu,
                    'memory' => $memory,
                    'disk' => $disk,
                    'swap' => 0,
                    'io' => 500,
                    'environment' => $environment,
                    'skip_scripts' => false,
                    'start_on_completion' => true,
                    'oom_killer' => (bool) config('user-creatable-servers.enable_oom_killer'),
                    'database_limit' => (int) config('user-creatable-servers.database_limit'),
                    'allocation_limit' => (int) config('user-creatable-servers.allocation_limit'),
                    'backup_limit' => (int) config('user-creatable-servers.backup_limit'),
                    'allocation_id' => $selection['primary']?->id,
                    'allocation_additional' => array_map(fn ($allocation) => $allocation->id, $selection['spares']),
                    'node_id' => $selection['node_id'],
                ];

                $stale = false;
                try {
                    $server = $service->handle($data, null, function (Server $created) use ($selection, &$stale) {
                        $expectedIds = array_values(array_filter(array_merge(
                            [$selection['primary']?->id],
                            array_map(fn ($allocation) => $allocation->id, $selection['spares']),
                        )));
                        $assignedIds = Allocation::query()
                            ->whereIn('id', $expectedIds)
                            ->where('server_id', $created->id)
                            ->pluck('id')
                            ->all();
                        if (count($assignedIds) !== count($expectedIds)) {
                            $stale = true;
                            throw new Exception('Selected allocations are no longer available.');
                        }
                    });
                } catch (Exception $e) {
                    if (!$stale) {
                        throw $e;
                    }
                }

                if ($server !== null) {
                    break;
                }
            }

            if ($server === null) {
                throw new NoViableAllocationException(trans('exceptions.deployment.no_viable_allocations'));
            }

            try {
                $server->forceFill([
                    'subdomain_limit' => config('user-creatable-servers.subdomain_limit'),
                ])->save();
            } catch (Exception) {
            }

            return $server;
        }

        return false;
    }

    /**
     * Egg variables that should receive a spare allocation port because the
     * caller left them empty or at their default value.
     *
     * @param  array<string, mixed>  $variables
     * @return EggVariable[]
     */
    protected function fillablePortVariables(Egg $egg, array $variables): array
    {
        $targets = [];
        foreach ($egg->variables->sortBy('sort') as $variable) {
            if (!$this->isFillablePortVariable($variable)) {
                continue;
            }
            $value = (string) ($variables[$variable->env_variable] ?? $variable->default_value);
            $default = (string) $variable->default_value;
            if ($value !== '' && $value !== $default && !($value === '0' && $default === '')) {
                continue;
            }
            $targets[] = $variable;
        }

        return $targets;
    }

    /**
     * Pick a primary allocation plus spare allocations for port variables.
     * With no spares wanted and no deployment ports configured, returns no
     * primary so creation stays allocationless, as upstream allows.
     *
     * @return array{primary: ?Allocation, spares: Allocation[], node_id: int}
     */
    protected function selectAllocations(int $cpu, int $memory, int $disk, int $spares): array
    {
        $tags = array_filter(explode(',', config('user-creatable-servers.deployment_tags')));
        $ports = array_filter(explode(',', config('user-creatable-servers.deployment_ports')));
        $nodes = app(FindViableNodesService::class)->handle($memory, $disk, $cpu, $tags)->pluck('id')->all();
        throw_if(empty($nodes), new NoViableNodeException(trans('exceptions.deployment.no_viable_nodes')));
        if ($spares === 0 && empty($ports)) {
            return ['primary' => null, 'spares' => [], 'node_id' => $nodes[0]];
        }
        $selector = app(AllocationSelectionService::class)->setDedicated(false)->setNodes($nodes)->setPorts($ports);
        $primary = $selector->handle();
        $selector->setNodes([$primary->node_id]);
        $picked = [$primary->id];
        $pickedPorts = [$primary->port];
        $spareModels = [];
        $limit = (int) config('user-creatable-servers.allocation_limit');
        $maxTotal = max(1, $limit);
        for ($i = 0; $i < $spares && count($picked) < $maxTotal; $i++) {
            $spare = $this->pickDistinctSpare($selector, $picked, $pickedPorts, $primary->node_id);
            if ($spare === null) {
                break;
            }
            $picked[] = $spare->id;
            $pickedPorts[] = $spare->port;
            $spareModels[] = $spare;
        }

        return ['primary' => $primary, 'spares' => $spareModels, 'node_id' => $primary->node_id];
    }

    /**
     * @param  int[]  $picked
     * @param  int[]  $pickedPorts
     */
    protected function pickDistinctSpare(AllocationSelectionService $selector, array $picked, array $pickedPorts, int $nodeId): ?Allocation
    {
        $free = Allocation::query()
            ->whereNull('server_id')
            ->where('node_id', $nodeId)
            ->whereNotIn('id', $picked)
            ->whereNotIn('port', $pickedPorts)
            ->exists();
        if (!$free) {
            return null;
        }

        for ($attempt = 0; $attempt < 100; $attempt++) {
            try {
                $candidate = $selector->handle();
            } catch (NoViableAllocationException) {
                return null;
            }
            if (!in_array($candidate->id, $picked, true) && !in_array($candidate->port, $pickedPorts, true)) {
                return $candidate;
            }
        }

        return null;
    }

    protected function isFillablePortVariable(EggVariable $variable): bool
    {
        if (strtoupper($variable->env_variable) === 'SERVER_PORT') {
            return false;
        }

        $tokens = array_merge(
            explode('_', strtoupper($variable->env_variable)),
            preg_split('/[^a-z]+/i', $variable->name) ?: [],
        );
        foreach ($tokens as $token) {
            if (strtoupper($token) === 'PORT') {
                return true;
            }
        }

        return false;
    }
}
