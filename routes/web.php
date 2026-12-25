<?php

use App\Http\Controllers\AlbumController;
use App\Http\Controllers\ArtistController;
use App\Http\Controllers\ArtworkExportController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\GenreController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\LastfmAuthController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\LibraryHealthController;
use App\Http\Controllers\MixerController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\PlaylistController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\QueueController;
use App\Http\Controllers\RadioStationController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SpotifyAuthController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\StreamController;
use Illuminate\Support\Facades\Route;

// Speakers pull audio here: no session, cookies or CSRF (every request would write a session row), only route binding.
Route::get('/stream/{track}', [StreamController::class, 'show'])->where('track', '[0-9]+')->name('stream')->withoutMiddleware([
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    \App\Http\Middleware\RedirectToSetupWizard::class,
]);

// Installable web app: manifest, service worker (from the root, so its scope is the whole site), offline page. No session, cookies or setup redirect.
foreach ([
    ['/manifest.webmanifest', 'manifest', 'pwa.manifest'],
    ['/sw.js', 'serviceWorker', 'pwa.sw'],
    ['/offline', 'offline', 'pwa.offline'],
] as [$uri, $method, $name]) {
    Route::get($uri, [\App\Http\Controllers\PwaController::class, $method])->name($name)->withoutMiddleware([
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
        \App\Http\Middleware\RedirectToSetupWizard::class,
    ]);
}

// ReMoment as a DLNA MediaServer (docs/architecture/import-and-dlna-server.md, part C): fetched and called by DLNA clients, so no
// session, cookies or CSRF. The controller answers 404 while the setting is off and 403 for a public address.
Route::prefix('upnp')->withoutMiddleware([
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    \App\Http\Middleware\RedirectToSetupWizard::class,
])->group(function () {
    Route::get('/description.xml', [\App\Http\Controllers\DlnaServerController::class, 'description'])->name('upnp.description');
    Route::get('/ContentDirectory.xml', [\App\Http\Controllers\DlnaServerController::class, 'contentDirectoryDescription']);
    Route::get('/ConnectionManager.xml', [\App\Http\Controllers\DlnaServerController::class, 'connectionManagerDescription']);
    Route::post('/ContentDirectory/control', [\App\Http\Controllers\DlnaServerController::class, 'contentDirectory']);
    Route::post('/ConnectionManager/control', [\App\Http\Controllers\DlnaServerController::class, 'connectionManager']);
});

// The same with a file extension (/stream/12.flac): renderers such as TVs decide the format from it.
// A device on this network playing a track of another server of the cloud account: signed by this server, passed through the agent.
Route::match(['GET', 'HEAD'], '/cloud-stream/{peer}/{remote}', \App\Http\Controllers\CloudStreamController::class)->whereNumber(['peer', 'remote'])->name('cloud.stream')->middleware('signed')->withoutMiddleware([
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    \App\Http\Middleware\RedirectToSetupWizard::class,
]);
Route::get('/stream/{track}.{extension}', [StreamController::class, 'show'])->where(['track' => '[0-9]+', 'extension' => '[A-Za-z0-9]+'])->name('stream.file')->withoutMiddleware([
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    \App\Http\Middleware\RedirectToSetupWizard::class,
]);

// An announcement clip (docs/api/announcements.md); fetched by speakers, so no session either.
Route::get('/announce/{name}.mp3', [\App\Http\Controllers\AnnouncementClipController::class, 'show'])->where('name', '[a-z0-9-]+')->name('announce.clip')->withoutMiddleware([
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    \App\Http\Middleware\RedirectToSetupWizard::class,
]);

// A generated test signal for the developer page's tone test; fetched by speakers, so no session either.
Route::get('/dev/tone/{name}.wav', [\App\Http\Controllers\DevToneController::class, 'show'])->where('name', '[a-z0-9-]+')->name('dev.tone')->withoutMiddleware([
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    \App\Http\Middleware\RedirectToSetupWizard::class,
]);

Route::get('/', function () {
    return redirect()->route('devices.index');
});

Route::redirect('/devices/discover', '/settings/devices')->name('devices.discover');
// Fleet pages before the resource: /devices/events and /devices/matrix are not device ids
Route::view('/devices/events', 'devices.events')->name('devices.events');
Route::view('/devices/matrix', 'devices.matrix')->name('devices.matrix');
Route::resource('devices', DeviceController::class);
Route::post('/devices/{device}/standby', [DeviceController::class, 'standby'])->name('devices.standby');
Route::post('/devices/{device}/hidden', [DeviceController::class, 'toggleHidden'])->name('devices.toggle-hidden');
Route::get('/history', [HistoryController::class, 'index'])->name('history.index');
Route::get('/stats', [StatsController::class, 'index'])->name('stats.index');
Route::get('/rooms', fn () => view('rooms.index'))->name('rooms.index');
Route::get('/multiroom', fn () => view('multiroom.index'))->name('multiroom.index');
Route::get('/tools', \App\Http\Controllers\ToolsController::class)->name('tools.index'); // the tools hub (docs/frontend/tools-menu.md)
Route::view('/tools/export', 'tools.export')->name('tools.export'); // music export: the list of exports, Standard and Full (docs/frontend/tools-menu.md)
Route::view('/tools/sync', 'tools.sync')->name('tools.sync'); // sync to a USB stick on a node: targets, rules, Sync now (docs/frontend/sync-page.md)
Route::get('/mixer', MixerController::class)->name('mixer'); // stem mixer, Full profile (docs/frontend/stem-mixer.md)
Route::get('/scenes', fn () => view('scenes.index'))->name('scenes.index');
Route::get('/scenes/create', fn () => view('scenes.edit', ['sceneId' => null]))->name('scenes.create');
Route::get('/scenes/{scene}/edit', fn (\App\Models\Scene $scene) => view('scenes.edit', ['sceneId' => $scene->id]))->name('scenes.edit');
Route::get('/receiver', fn () => view('receiver'))->name('receiver');
Route::get('/player', fn () => view('player'))->name('player');
Route::get('/artists', [ArtistController::class, 'index'])->name('artists.index');
Route::get('/radio/nts', fn () => abort_unless(\App\Domain\Radio\RadioSettings::ntsEnabled(), 404) ?? view('radio.nts'))->name('radio.nts');
Route::post('/radio/import-nts', [RadioStationController::class, 'importNts'])->name('radio.import-nts');
Route::resource('radio', RadioStationController::class);
Route::post('/radio/{radio}/favorite', [RadioStationController::class, 'favorite'])->name('radio.favorite');
Route::post('/radio/{radio}/play/{device}', [RadioStationController::class, 'play'])->name('radio.play');
Route::get('/artists/{artist}', [ArtistController::class, 'show'])->name('artists.show');
Route::post('/artists/{artist}/play/{device}', [ArtistController::class, 'play'])->name('artists.play');
Route::post('/artists/{artist}/favorite', [ArtistController::class, 'favorite'])->name('artists.favorite');
Route::get('/albums', [AlbumController::class, 'index'])->name('albums.index');
Route::get('/albums/{album}', [AlbumController::class, 'show'])->name('albums.show');
Route::post('/devices/{device}/queue', [QueueController::class, 'store'])->name('devices.queue.add');
Route::post('/albums/{album}/play/{device}', [AlbumController::class, 'play'])->name('albums.play');
Route::post('/albums/{album}/favorite', [AlbumController::class, 'favorite'])->name('albums.favorite');
Route::post('/albums/{album}/discover-hidden', [AlbumController::class, 'discoverHidden'])->name('albums.discover-hidden');
Route::post('/tracks/{track}/favorite', [AlbumController::class, 'favoriteTrack'])->name('tracks.favorite');
Route::post('/tracks/{track}/play/{device}', [DeviceController::class, 'playTrack'])->name('tracks.play');
Route::post('/external/spotify/artists/{spotifyArtistId}/play/{device}', [DeviceController::class, 'playSpotifyArtist'])->where('spotifyArtistId', '[A-Za-z0-9]{10,40}')->name('external.artist.play');
Route::post('/spotify/tracks/{spotifyTrackId}/play/{device}', [DeviceController::class, 'playSpotifyTrack'])->where('spotifyTrackId', '[A-Za-z0-9]+')->name('spotify.tracks.play');
Route::get('/genres', [GenreController::class, 'index'])->name('genres.index');
Route::get('/genres/{slug}', [GenreController::class, 'show'])->name('genres.show');
Route::get('/library', [LibraryController::class, 'index'])->name('library.index');
Route::post('/library/shuffle', [LibraryController::class, 'shuffle'])->name('library.shuffle');
Route::post('/library/listening-modes/{mode}', [LibraryController::class, 'playListeningMode'])->name('library.listening-modes.play');
Route::get('/library/tracks', [LibraryController::class, 'tracks'])->name('library.tracks');
Route::post('/library/tracks/shuffle', [LibraryController::class, 'shuffleTracks'])->name('library.tracks.shuffle');
Route::get('/library/favorites', [LibraryController::class, 'favorites'])->name('library.favorites');
Route::get('/library/wishlist', [LibraryController::class, 'wishlist'])->name('library.wishlist');
// The Discover hub: rediscover shelves, new releases, listening modes and picks (docs/frontend/discover.md).
Route::get('/library/discover', fn () => view('library.discover', ['scope' => \App\Domain\Library\LeadingSource::forRequest(request())]))->name('library.discover');
Route::view('/library/collection', 'library.collection')->name('library.collection');
Route::view('/library/podcasts', 'library.podcasts')->name('library.podcasts'); // subscriptions and episodes (docs/frontend/podcasts.md)
// Streaming is a scope of the library page now (your live Spotify above the DLNA shelves); the old page address keeps working.
Route::redirect('/library/streaming', '/library?scope=streaming')->name('library.streaming');

// An external service's albums and artists (Spotify), browsable also for artists the library lacks (docs/frontend/library.md).
Route::get('/external/{provider}/albums/{id}', fn (string $provider, string $id) => view('external.album', compact('provider', 'id')))
    ->where(['provider' => '[a-z]+', 'id' => '[A-Za-z0-9]{10,40}'])->name('external.album');
Route::get('/external/{provider}/playlists/{id}', fn (string $provider, string $id) => view('external.playlist', compact('provider', 'id')))
    ->where(['provider' => '[a-z]+', 'id' => '[A-Za-z0-9]{10,40}'])->name('external.playlist');
Route::get('/external/{provider}/artists/{id}', fn (string $provider, string $id) => view('external.artist', compact('provider', 'id')))
    ->where(['provider' => '[a-z]+', 'id' => '[A-Za-z0-9]{10,40}'])->name('external.artist');
// Whose library this browser uses: open to everyone, a cookie (docs/architecture/multi-user.md)
Route::get('/owners', [\App\Http\Controllers\OwnerController::class, 'index'])->name('owners.index');
Route::post('/owners', [\App\Http\Controllers\OwnerController::class, 'select'])->name('owners.select');
Route::delete('/owners', [\App\Http\Controllers\OwnerController::class, 'clear'])->name('owners.clear');
Route::get('/playlists', [PlaylistController::class, 'index'])->name('playlists.index');
Route::post('/playlists', [PlaylistController::class, 'store'])->name('playlists.store');
Route::get('/playlists/{playlist}', [PlaylistController::class, 'show'])->name('playlists.show');
Route::delete('/playlists/{playlist}', [PlaylistController::class, 'destroy'])->name('playlists.destroy');
Route::post('/playlists/{playlist}/tracks', [PlaylistController::class, 'addTracks'])->name('playlists.tracks.add');
Route::post('/playlists/{playlist}/play/{device}', [PlaylistController::class, 'play'])->name('playlists.play');

Route::post('/player/select/{device}', [PlayerController::class, 'select'])->name('player.select');
Route::delete('/player', [PlayerController::class, 'clear'])->name('player.clear');

// Party: the guest page behind a device's party link (docs/frontend/party.md)
Route::get('/party/{token}', \App\Http\Controllers\PartyController::class)->name('party');
// Tap to play: the page behind a tag's QR code plays its target (docs/api/tags.md)
Route::get('/t/{uid}', \App\Http\Controllers\TagPageController::class)->name('tags.play');
Route::get('/devices/{device}/technical', fn (\App\Models\Device $device) => view('devices.technical', ['device' => $device]))->name('devices.technical');
Route::get('/devices/{device}/settings', fn (\App\Models\Device $device) => view('devices.settings', ['device' => $device]))->name('devices.settings');

Route::get('/dashboard', function () {
    return redirect()->route('devices.index');
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');

    Route::get('/artists/{artist}/settings', fn (\App\Models\Media\Artist $artist) => view('artists.settings', ['artist' => $artist]))->name('artists.settings');
    Route::delete('/artists/{artist}', [ArtistController::class, 'destroy'])->name('artists.destroy');
    Route::delete('/albums/{album}', [AlbumController::class, 'destroy'])->name('albums.destroy');
    Route::delete('/tracks/{track}', [AlbumController::class, 'destroyTrack'])->name('tracks.destroy');

    Route::get('/setup', fn () => view('setup.index'))->name('setup.index');

    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
    Route::get('/settings/users', [SettingsController::class, 'users'])->name('settings.users');
    Route::post('/settings/peer-requests/{id}', [SettingsController::class, 'decidePeerRequest'])->name('settings.peer-requests.decide');
    Route::delete('/settings/app-tokens/{token}', [SettingsController::class, 'revokeAppToken'])->name('settings.app-tokens.destroy');
    Route::get('/settings/health', [SettingsController::class, 'health'])->name('settings.health');
    Route::get('/settings/health/diagnostics', [\App\Http\Controllers\DiagnosticsController::class, 'download'])->name('settings.health.diagnostics');
    Route::view('/settings/manager', 'settings.manager')->name('settings.manager');
    Route::get('/settings/developer', fn () => view('settings.developer'))->name('settings.developer');
    Route::get('/settings/analysis', fn () => view('settings.analysis'))->name('settings.analysis');
    Route::get('/settings/library-health', [LibraryHealthController::class, 'index'])->name('settings.library-health');
    Route::get('/settings/library-health/{report}', [LibraryHealthController::class, 'show'])->name('settings.library-health.show');

    Route::get('/settings/devices', [SettingsController::class, 'devices'])->name('settings.devices');

    Route::get('/settings/peers', [\App\Http\Controllers\PeerSettingsController::class, 'index'])->name('settings.peers');
    Route::post('/settings/peers', [\App\Http\Controllers\PeerSettingsController::class, 'store'])->name('settings.peers.store');
    Route::post('/settings/peers/{peer}/refresh', [\App\Http\Controllers\PeerSettingsController::class, 'refresh'])->name('settings.peers.refresh');
    Route::delete('/settings/peers/{peer}', [\App\Http\Controllers\PeerSettingsController::class, 'destroy'])->name('settings.peers.destroy');
    Route::get('/settings/cloud', [\App\Http\Controllers\CloudSettingsController::class, 'index'])->name('settings.cloud');
    Route::post('/settings/cloud/pair', [\App\Http\Controllers\CloudSettingsController::class, 'pair'])->name('settings.cloud.pair');
    Route::get('/settings/cloud/{peer}/browse', [\App\Http\Controllers\CloudBrowseController::class, 'index'])->whereNumber('peer')->name('settings.cloud.browse');
    Route::post('/settings/cloud/{peer}/play', [\App\Http\Controllers\CloudBrowseController::class, 'play'])->whereNumber('peer')->name('settings.cloud.play');
    Route::post('/settings/cloud/{peer}/mirror', [\App\Http\Controllers\CloudBrowseController::class, 'mirror'])->whereNumber('peer')->name('settings.cloud.mirror');
    Route::post('/settings/cloud/{peer}/import', [\App\Http\Controllers\CloudBrowseController::class, 'import'])->whereNumber('peer')->name('settings.cloud.import');
    Route::post('/settings/cloud/unpair', [\App\Http\Controllers\CloudSettingsController::class, 'unpair'])->name('settings.cloud.unpair');
    Route::get('/settings/owners', [\App\Http\Controllers\OwnerSettingsController::class, 'index'])->name('settings.owners');
    Route::post('/settings/owners', [\App\Http\Controllers\OwnerSettingsController::class, 'store'])->name('settings.owners.store');
    Route::put('/settings/owners/{owner}', [\App\Http\Controllers\OwnerSettingsController::class, 'update'])->name('settings.owners.update');
    Route::delete('/settings/owners/{owner}', [\App\Http\Controllers\OwnerSettingsController::class, 'destroy'])->name('settings.owners.destroy');

    Route::get('/settings/dlna', [SettingsController::class, 'dlna'])->name('settings.dlna');
    Route::post('/settings/dlna/discover', [SettingsController::class, 'dlnaDiscover'])->name('settings.dlna.discover');
    Route::post('/settings/dlna/server', [SettingsController::class, 'dlnaServerSave'])->name('settings.dlna.server');
    Route::post('/settings/dlna/{server}/scan', [SettingsController::class, 'dlnaScan'])->name('settings.dlna.scan');
    Route::delete('/settings/dlna/{server}', [SettingsController::class, 'dlnaDestroy'])->name('settings.dlna.destroy');

    Route::get('/settings/storage', fn () => view('settings.storage'))->name('settings.storage');
    Route::get('/settings/storage/albums/{album}', fn (\App\Models\Media\Album $album) => view('settings.storage-album', ['album' => $album]))->name('settings.storage.album');
    Route::post('/settings/storage/uploads', [\App\Http\Controllers\LibraryUploadController::class, 'start'])->name('settings.storage.uploads.start');
    Route::post('/settings/storage/uploads/{id}', [\App\Http\Controllers\LibraryUploadController::class, 'receive'])->name('settings.storage.uploads.receive');

    Route::get('/settings/library', [SettingsController::class, 'library'])->name('settings.library');
    Route::post('/settings/library', [SettingsController::class, 'librarySave'])->name('settings.library.save');
    Route::post('/settings/history', [SettingsController::class, 'historySave'])->name('settings.history.save');

    Route::get('/settings/mqtt', [SettingsController::class, 'mqtt'])->name('settings.mqtt');
    Route::post('/settings/mqtt/home-assistant', [SettingsController::class, 'homeAssistantSave'])->name('settings.mqtt.home-assistant');
    Route::post('/settings/mqtt/home-assistant/publish', [SettingsController::class, 'homeAssistantPublish'])->name('settings.mqtt.home-assistant.publish');
    Route::get('/settings/mqtt/home-assistant/package', [SettingsController::class, 'homeAssistantPackage'])->name('settings.mqtt.home-assistant.package');

    Route::get('/settings/services', fn () => view('settings.services'))->name('settings.services');
    Route::get('/settings/spotify', [SettingsController::class, 'spotify'])->name('settings.spotify');
    Route::get('/settings/beolink', [SettingsController::class, 'beolink'])->name('settings.beolink');
    Route::post('/settings/beolink/leave', [SettingsController::class, 'beolinkLeave'])->name('settings.beolink.leave');
    Route::get('/settings/lastfm', [SettingsController::class, 'lastfm'])->name('settings.lastfm');

    Route::get('/settings/spotify-connect', [SettingsController::class, 'spotifyConnect'])->name('settings.spotify-connect');
    Route::post('/settings/spotify-connect', [SettingsController::class, 'spotifyConnectSave'])->name('settings.spotify-connect.save');

    Route::post('/settings/spotify/credentials', [SpotifyAuthController::class, 'saveCredentials'])->name('spotify.credentials');
    Route::get('/settings/spotify/authorize', [SpotifyAuthController::class, 'authorize'])->name('spotify.authorize');
    Route::get('/settings/spotify/callback', [SpotifyAuthController::class, 'callback'])->name('spotify.callback');
    Route::post('/settings/spotify/disconnect', [SpotifyAuthController::class, 'disconnect'])->name('spotify.disconnect');

    Route::get('/settings/lastfm/authorize', [LastfmAuthController::class, 'authorize'])->name('lastfm.authorize');
    Route::get('/settings/lastfm/callback', [LastfmAuthController::class, 'callback'])->name('lastfm.callback');
    Route::post('/settings/lastfm/sources', [SettingsController::class, 'lastfmSources'])->name('settings.lastfm.sources');
    Route::post('/settings/lastfm/disconnect', [LastfmAuthController::class, 'disconnect'])->name('lastfm.disconnect');

    Route::get('/settings/clients', [SettingsController::class, 'clients'])->name('settings.clients');
    Route::view('/settings/tags', 'settings.tags')->name('settings.tags');
    Route::view('/settings/announcements', 'settings.announcements')->name('settings.announcements');
    Route::post('/settings/clients/artwork-export', [ArtworkExportController::class, 'store'])->name('settings.clients.artwork-export');
    Route::get('/settings/clients/artwork-export/download', [ArtworkExportController::class, 'download'])->name('settings.clients.artwork-export.download');
});

require __DIR__.'/auth.php';
