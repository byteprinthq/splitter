<?php

declare(strict_types=1);

namespace Splitter;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Contracts\Allocations\AssignsAllocations;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Contracts\Databases\DeploysServerDatabases;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Contracts\Servers\TogglesServerSuspension;
use Pterodactyl\Contracts\Servers\UpdatesServerBuild;
use Pterodactyl\Contracts\Servers\UpdatesServerDetails;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Throwable;

final class SplitterProvider extends ExtensionProvider
{
    public function register(): void
    {
        // One for the whole process: controllers and wrappers have to see the same one. It is always put back at the end of a step.
        $this->app->singleton(Inside::class);
    }

    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // What the activity log says. The panel reads its own words from files, so ours are files beside them.
        $this->app->make('translation.loader')->addPath($this->extensionPath('resources', 'activity'));
        $this->registerPermissions((string) trans('ext-splitter::settings.rights'), [
            'view' => (string) trans('ext-splitter::settings.right_view'),
            'create' => (string) trans('ext-splitter::settings.right_create'),
            'share' => (string) trans('ext-splitter::settings.right_share'),
            'dissolve' => (string) trans('ext-splitter::settings.right_dissolve'),
        ]);
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        $this->registerCommands([TickCommand::class]);
        // A run that is killed leaves its mark behind, and none starts until it expires. Two at once do no harm: each change has a lock of its own.
        $this->registerSchedule(fn (Schedule $schedule) => $schedule->command('splitter:tick')->everyMinute()->when(TickCommand::waits(...))->withoutOverlapping(3)->runInBackground());

        $this->wrapAction(UpdatesServerBuild::class, fn (UpdatesServerBuild $inner): UpdatesServerBuild => $this->app->make(Wrap\Build::class, ['inner' => $inner]));
        $this->wrapAction(TogglesServerSuspension::class, fn (TogglesServerSuspension $inner): TogglesServerSuspension => $this->app->make(Wrap\Suspend::class, ['inner' => $inner]));
        $this->wrapAction(DeletesServers::class, fn (DeletesServers $inner): DeletesServers => $this->app->make(Wrap\Delete::class, ['inner' => $inner]));
        $this->wrapAction(UpdatesServerDetails::class, fn (UpdatesServerDetails $inner): UpdatesServerDetails => $this->app->make(Wrap\Details::class, ['inner' => $inner]));
        $this->wrapAction(AssignsAllocations::class, fn (AssignsAllocations $inner): AssignsAllocations => new Wrap\Ports($inner));
        $this->wrapAction(DeploysServerDatabases::class, fn (DeploysServerDatabases $inner): DeploysServerDatabases => new Wrap\Databases($inner));
        $this->wrapAction(InitiatesBackups::class, fn (InitiatesBackups $inner): InitiatesBackups => new Wrap\Backups($inner));

        // Both run inside the panel's own transaction: the book knows the server from the moment it exists, and forgets it when it goes.
        Server::created(function (Server $server): void {
            $this->app->make(Inside::class)->making?->forceFill(['server_id' => $server->id])->save();
        });
        Server::deleted(function (Server $server): void {
            Book::forget($server->id);
        });
        // Rights that are taken away on the main server are taken away where they were copied to. Written down in the panel's own transaction, done after it.
        $follow = function (Subuser $one): void {
            $family = Family::query()->where('server_id', $one->server_id)->whereHas('parts', fn ($parts) => $parts->whereNotNull("people->$one->user_id"))->first();
            if (! $family) {
                return;
            }
            $family->forceFill(['unsettled_at' => now()])->save();
            DB::afterCommit(function () use ($family): void {
                try {
                    $this->app->make(Lock::class)->hold($family->server_id, fn () => $this->app->make(Book::class)->settle($family));
                } catch (Throwable $trouble) {
                    // The next run of the command does it.
                    report($trouble);
                }
            });
        };
        Subuser::updated($follow);
        Subuser::deleted(function (Subuser $one) use ($follow): void {
            $follow($one);
            // Whoever is let in again by hand after this was not let in by the copy.
            $part = Part::query()->where('server_id', $one->server_id)->first();
            if (isset($part->people[$one->user_id])) {
                $part->forceFill(['people' => array_diff_key($part->people, [$one->user_id => 0])])->save();
            }
        });
        // The servers stay as they are. The book goes with the extension.
        Event::listen(function (ExtensionRemoved $removed): void {
            if ($removed->identifier === 'splitter') {
                Schema::dropIfExists('splitter_eggs');
                Schema::dropIfExists('splitter_parts');
                Schema::dropIfExists('splitter_families');
                DB::table('migrations')->whereIn('migration', ['2026_12_23_000000_create_splitter_tables', '2026_12_23_100000_add_ending_and_people_to_splitter_tables', '2026_12_23_200000_index_what_splitter_still_has_to_do'])->delete();
            }
        });
    }
}
