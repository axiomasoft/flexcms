<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Media probe
    |--------------------------------------------------------------------------
    |
    | The probe timeout may be lowered per installation; the implementation
    | never allows it above 15 seconds and rejects oversized ffprobe output.
    |
    */

    'probe' => [
        'timeout_seconds' => 15,
        'max_bytes' => 26214400,
    ],

    /*
    |--------------------------------------------------------------------------
    | Waveform envelope
    |--------------------------------------------------------------------------
    |
    | How many peak buckets the voice probe distils a clip into for the
    | scrubbable renderer. We store a PEAK ENVELOPE — one normalized
    | 0..100 amplitude per bucket — never the raw PCM samples. A modest, fixed
    | bucket count keeps the meta compact and the client render trivial.
    |
    */

    'waveform' => [
        'peaks' => 64,

        /*
        | Hard cap (seconds) on how much audio the probe DECODES for the envelope.
        | Passed to ffmpeg as `-t`: ffmpeg decodes faster than realtime, so without
        | it a small, highly-compressed but hours-long upload would emit an unbounded
        | PCM stream that OOMs the synchronous upload worker. Peaks cover at most the
        | first `max_seconds` of an over-long clip (acceptable degradation). Values
        | outside 1..300 fail configuration compilation; choose a lower value if needed.
        */
        'max_seconds' => 300,
    ],

];
