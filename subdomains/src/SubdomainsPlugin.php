<?php

namespace Boy132\Subdomains;

use App\Contracts\Plugins\HasPluginSettings;
use App\Filament\Server\Widgets\ServerOverview;
use App\Traits\EnvironmentWriterTrait;
use Boy132\Subdomains\Filament\Server\Widgets\SubdomainsServerOverview;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Panel;
use Livewire\Livewire;

class SubdomainsPlugin implements HasPluginSettings, Plugin
{
    use EnvironmentWriterTrait;

    public function getId(): string
    {
        return 'subdomains';
    }

    public function register(Panel $panel): void
    {
        $id = str($panel->getId())->title();

        $panel->discoverResources(plugin_path($this->getId(), "src/Filament/$id/Resources"), "Boy132\\Subdomains\\Filament\\$id\\Resources");
        $panel->discoverPages(plugin_path($this->getId(), "src/Filament/$id/Pages"), "Boy132\\Subdomains\\Filament\\$id\\Pages");
    }

    public function boot(Panel $panel): void
    {
        if ($panel->getId() === 'server' && config('subdomains.display_srv_address', false)) {
            $alias = app('livewire.factory')->resolveComponentName(ServerOverview::class);
            Livewire::component($alias, SubdomainsServerOverview::class);
        }
    }

    public function getSettingsFormData(): array
    {
        $data = config('subdomains');

        $data['blacklist'] = array_filter(explode(',', $data['blacklist']));

        return $data;
    }

    public function getSettingsForm(): array
    {
        return [
            TextInput::make('token')
                ->label(trans('subdomains::strings.api_token'))
                ->required()
                ->hintIcon('tabler-question-mark')
                ->hintIconTooltip(trans('subdomains::strings.api_token_help')),
            TagsInput::make('blacklist')
                ->label(trans('subdomains::strings.subdomain_blacklist'))
                ->hintIcon('tabler-question-mark')
                ->hintIconTooltip(trans('subdomains::strings.subdomain_blacklist_help')),
            Toggle::make('display_srv_address')
                ->label(trans('subdomains::strings.display_srv_address'))
                ->hintIcon('tabler-question-mark')
                ->hintIconTooltip(trans('subdomains::strings.display_srv_address_help')),
        ];
    }

    public function saveSettings(array $data): void
    {
        $this->writeToEnvironment([
            'SUBDOMAINS_CLOUDFLARE_TOKEN' => $data['token'],
            'SUBDOMAINS_BLACKLIST' => implode(',', $data['blacklist']),
            'SUBDOMAINS_DISPLAY_SRV_ADDRESS' => ($data['display_srv_address'] ?? false) ? 'true' : 'false',
        ]);

        Notification::make()
            ->title('Settings saved')
            ->success()
            ->send();
    }
}
