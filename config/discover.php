<?php

/*
| Discover (workstream 4, docs/frontend/discover.md): the thresholds of the rediscover shelves, in one place. Everything reads
| the play history and the favourites: no external calls, no new table. A client never decides these, so a change here needs no
| client release.
*/
return [

    /* Items per shelf (the API's `limit` may ask for fewer or up to `max_items`). */
    'items' => (int) env('DISCOVER_ITEMS', 18),

    'max_items' => 60,

    /* Seconds a shelf's selection is kept (plays change all day; a short cache keeps the aggregate queries off every visit). */
    'cache_seconds' => (int) env('DISCOVER_CACHE_SECONDS', 300),

    /* No play for this many days counts as "not played for a long time" (forgotten favourites, "you used to play"). */
    'stale_days' => (int) env('DISCOVER_STALE_DAYS', 180),

    /* "Not played in a year": the last play is at least this old. */
    'long_ago_days' => (int) env('DISCOVER_LONG_AGO_DAYS', 365),

    /*
    | What counts as "you used to play it": an album or artist you listened to on at least this many different days, a track at
    | least this many times (an album played through once is many track plays but one day, so days measure liking better).
    */
    'album_min_days' => 4,

    'artist_min_days' => 6,

    'track_min_plays' => 4,

    /* "On this day": plays within this many days either side of today's date in an earlier year, looking back this many years. */
    'on_this_day_window' => 3,

    'on_this_day_years' => 10,

    /* New releases shelf of the hub and of the API section: how far back (releases still to come are always included). */
    'new_release_days' => 90,

    /* "Mixes well with ..." starts from the most recent play of an analysed track within this many days. */
    'mix_seed_days' => 30,

    /*
    | Shelves that need no play history (so a new or imported library is not empty): "buried treasure" are albums in the library for
    | at least `buried_days` and never played; every such shelf picks from at most `pool` candidates, shuffled by the date (the same
    | picks all day, new ones tomorrow).
    */
    'buried_days' => 60,

    'pool' => 500,

    /* "Released on this day": albums whose release date is within this many days of today's date in an earlier year, up to this many years back. */
    'released_window' => 2,

    'released_years' => 70,

    /* The daily mix: how many tracks of each kind, and the least it needs to be shown. */
    'daily_mix' => [
        'forgotten_tracks' => 8,
        'deep_cuts' => 6,
        'buried_treasure' => 6,
        'min_tracks' => 5,
    ],

    /*
    | "Artists you don't have yet" (docs/architecture/streaming-discovery.md): how many played artists it starts from and how far back,
    | how many similar artists of each ListenBrainz answer count and for how many days that answer is kept, and how many suggestions stay.
    */
    'suggested_artists' => [
        'seeds' => 40,
        'seed_days' => 180,
        'similar' => 50,
        'similar_days' => 14,
        'keep' => 60,
    ],

    /*
    | Seasonal albums are not suggested out of season. An album counts when its name contains one of `terms` (any case) or it has one
    | of `genres`; `from` and `to` are "MM-DD" and may wrap over the new year. Empty the list to suggest everything all year. An
    | album can also be hidden by hand (the Discover page, the album page).
    */
    'seasonal' => [
        'christmas' => [
            'from' => '11-20',
            'to' => '01-06',
            'terms' => ['christmas', 'xmas', 'x-mas', 'kerst', 'weihnacht', 'noël', 'navidad', 'natale'],
            'genres' => ['Christmas', 'Holiday', 'Christmas Music'],
        ],
    ],

    /* An artist tour (docs/api/artist-tour.md): how many tracks it has at most. */
    'tour_length' => 15,

];
