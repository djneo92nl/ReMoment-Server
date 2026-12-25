<?php

use App\Domain\Health\Heartbeat;
use App\Domain\Health\Queues;
use App\Domain\Health\QueueWatchdog;
use App\Domain\Profile\Profile;
use App\Jobs\QueueHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Profiles (docs/architecture/profiles.md): a task that belongs to a feature the active profile lacks is skipped with ->when();
// the base (devices, radio, history, backup, health, alerts) runs in every profile.
Schedule::command('device:sync-sources')->weekly();

// Finds new devices for the list at /settings/devices; never adds one (DEVICE_AUTO_DISCOVER=false turns it off).
if (config('devices.auto_discover')) {
    Schedule::command('device:discover')->hourly()->withoutOverlapping(120)->runInBackground();
}

Schedule::command('artwork:backfill')->daily()->when(fn () => Profile::allows('library'));
Schedule::command('artwork:measure-covers')->daily()->when(fn () => Profile::allows('library'));
Schedule::command('artwork:prerender')->daily()->when(fn () => Profile::allows('library'));
Schedule::command('cloud:mirror')->hourly()->withoutOverlapping(120)->when(fn () => Profile::allows('library') && \App\Domain\Cloud\CloudMirror::peers() !== []);
Schedule::command('library:enrich')->daily()->when(fn () => Profile::allows('enrichment'));
Schedule::command('library:lyrics-analysis')->dailyAt('03:20')->when(fn () => Profile::allows('enrichment'));
Schedule::command('concerts:sync')->dailyAt('03:10')->when(fn () => Profile::allows('enrichment') && \App\Domain\Concerts\ConcertSettings::enabled());
Schedule::command('playlists:refresh-smart')->daily()->when(fn () => Profile::allows('library'));
// Plays older than the retention setting (default: keep forever, so a no-op); only rows of `plays` go.
// Players that stopped reporting (reinstalls, unsigned builds) are hidden, never deleted (docs/api/players.md)
Schedule::command('players:hide-stale')->dailyAt('04:10')->when(fn () => Profile::allows('devices'));
Schedule::command('history:prune')->dailyAt('04:20')->when(fn () => Profile::allows('history'));
// The device event log (docs/architecture/devices-pages.md): a state key that expired without a word is marked unreachable, old rows go.
Schedule::call(fn () => \App\Domain\Device\DeviceEvents::detectStale())->everyFiveMinutes()->name('device-stale-check');
Schedule::call(fn () => \App\Domain\Device\DeviceEvents::prune())->dailyAt('04:30')->name('device-events-prune');
Schedule::command('radio:refresh')->weekly();
Schedule::command('radio:fix-artwork')->weekly();
Schedule::call(fn () => \App\Domain\Radio\RadioPlayLog::prune())->daily()->name('radio-plays-prune');

// Discography of the library's artists from MusicBrainz (release-groups), a bounded batch per night, and the link/wish bookkeeping after it.
Schedule::command('catalogue:sync')->dailyAt('02:30')->when(fn () => Profile::allows('catalogue'));
Schedule::command('catalogue:new-releases')->dailyAt('02:15')->when(fn () => Profile::allows('catalogue'));
Schedule::command('catalogue:availability')->dailyAt('03:00')->when(fn () => Profile::allows('catalogue'));
Schedule::command('catalogue:wanted-tracks')->dailyAt('03:10')->when(fn () => Profile::allows('catalogue'));
Schedule::command('catalogue:suggest-artists')->dailyAt('03:20')->when(fn () => Profile::allows('catalogue'));
Schedule::command('catalogue:reconcile')->dailyAt('05:00')->when(fn () => Profile::allows('catalogue'));

// Audio analysis (loudness, fingerprints, BPM/key/mood) of the own files; a bounded batch on its own queue, off by default (ANALYSIS_ENABLED).
Schedule::command('library:analyze')->dailyAt('02:00')->when(fn () => Profile::allows('analysis'));

// The optional sqlite-vec index of the sound embeddings (similar tracks), only while it is the chosen engine; without it queries scan the table.
Schedule::command('similar:index')->dailyAt('04:40')->when(fn () => Profile::allows('analysis') && config('similar.engine') === 'sqlite-vec');

// Opt-in (STEMS_NIGHTLY): stems for tracks that have none, a time-budgeted batch for the single `stems` worker, in the same night window.
Schedule::command('library:analyze-stems')->dailyAt('02:00')->when(fn () => Profile::allows('deep_analysis') && config('analysis.stems_nightly'));
// Kept stem audio of files that were removed or changed (kind `stem_audio`, docs/architecture/stems-service.md).
Schedule::command('stems:prune')->dailyAt('03:30')->when(fn () => Profile::allows('deep_analysis'));

// Picks up files added, changed or removed outside the app in the storage locations (queued; see docs/architecture/file-storage.md).
Schedule::command('library:scan-files --queue')->dailyAt('03:30')->when(fn () => Profile::allows('file_storage'));
// Finished exports older than EXPORT_KEEP_HOURS and the exports/ directory over EXPORT_DIR_MAX_GB (docs/architecture/export.md)
Schedule::command('export:prune')->hourly()->withoutOverlapping(30)->when(fn () => Profile::allows('file_storage'));
// The shared cache of prepared sync files, kept under SYNC_CACHE_GB (docs/architecture/offline-sync.md section 5)
Schedule::command('sync:prune')->hourly()->withoutOverlapping(30)->when(fn () => Profile::allows('file_storage'));

// Folds duplicate artists/albums/tracks together (ids of merged records disappear), so weekly and off-hours.
Schedule::command('library:merge-duplicates --force')->weeklyOn(0, '04:00')->withoutOverlapping(240)->when(fn () => Profile::allows('library'));

// Fills and refreshes the cached library overviews (LibraryCache), so a visit never pays for a cold or stale one.
// The overlap lock expires after 10 minutes: the default is 24 h, and a run killed by a restart never clears it (Redis survives), so the warm-up would stay off for a day.
Schedule::command('library:warm')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground()->when(fn () => Profile::allows('library'));

// Nightly backup of the database and settings, keeping the last BACKUP_KEEP archives (docs/architecture/backup-restore.md); /settings/health warns when it stops.
Schedule::command('backup:run')->dailyAt('01:30')->withoutOverlapping(120);

// failed_jobs only grows otherwise; a month is enough to look at a failure.
Schedule::command('queue:prune-failed --hours=720')->dailyAt('04:30');

// Health heartbeats — see App\Domain\Health\Heartbeat and /settings/health.
Schedule::call(function () {
    Heartbeat::beat(Heartbeat::SCHEDULER);
    foreach (Queues::heartbeat() as $queue) {
        QueueHeartbeat::dispatch($queue);
    }
})->everyMinute()->name('health-heartbeat');

// Kills a hung default-queue worker so supervisor starts a new one (a stale queue beat while the scheduler beats).
Schedule::call(fn () => (new QueueWatchdog)->run())->everyMinute()->name('queue-watchdog');

// Volume limits (VolumeLimits): a device louder than its limit now, e.g. when quiet hours begin, is lowered. Cache only.
Schedule::call(fn () => \App\Domain\Device\VolumeLimits::enforceDue())->everyMinute()->name('volume-limits');

// Raises and resolves alerts for the conditions above and the devices (docs/architecture/alerts.md); never slows the heartbeat.
Schedule::command('alerts:check')->everyMinute()->withoutOverlapping(5)->name('alerts-check');
Schedule::call(fn () => \App\Domain\Alerts\Alerts::prune())->dailyAt('04:45')->name('alerts-prune');

// Home Assistant discovery (opt-in, docs/architecture/home-assistant.md): states every five minutes, configs hourly through their dedupe key, so a restarted HA gets them again; the server never subscribes to HA's birth message.
Schedule::call(fn () => app(\App\Domain\HomeAssistant\DiscoveryPublisher::class)->publishAll())->everyFiveMinutes()->name('ha-discovery')
    ->when(fn () => Profile::allows('home_assistant') && \App\Domain\HomeAssistant\HomeAssistant::enabled());

// Scenes with a schedule that say now (docs/api/scenes.md); each is queued, so a scene with delays never holds the scheduler.
Schedule::call(fn () => app(\App\Domain\Scenes\SceneRunner::class)->runDue())->everyMinute()->name('scenes-run-due')->when(fn () => Profile::allows('scenes'));

// Line-in (docs/architecture/line-in.md): stop a node's capture when nobody listens to its mount any more. Only while something is wanted.
Schedule::call(fn () => \App\Domain\LineIn\LineIns::sweep())->everyMinute()->name('line-in-sweep')
    ->when(fn () => Profile::allows('line_in') && \App\Domain\LineIn\LineIns::anyWanted());

// CD player (docs/architecture/node-ripper.md): stop a node's disc when nobody listens to its mount any more. Only while something is wanted.
Schedule::call(fn () => \App\Domain\CdPlayer\CdPlayers::sweep())->everyMinute()->name('cd-player-sweep')
    ->when(fn () => Profile::allows('line_in') && \App\Domain\CdPlayer\CdPlayers::anyWanted());

// Podcasts (workstream 8.2, docs/api/podcasts.md): queue the feeds that are due; each is a conditional GET, spaced out.
Schedule::command('podcasts:refresh')->everyThirtyMinutes()->withoutOverlapping(30)->when(fn () => Profile::allows('podcasts'));
