<?php

declare(strict_types=1);

namespace App\Assistant;

/**
 * Tells what whisper.cpp writes for silence and noise from what a person said.
 *
 * Whisper makes up a few phrases when it is given audio with no speech in it ("Thanks for watching."). Such a
 * transcript must never reach the Assistant as if it were Sky's words. The annotations whisper marks
 * non-speech with, like "[BLANK_AUDIO]", are removed earlier: see {@see \App\Voice\Transcriber::clean()}.
 */
final class NoSpeech
{
    /** What whisper makes up, lower case and without punctuation. */
    private const array PHRASES = [
        'you', 'thank you', 'thanks', 'thank you very much', 'thanks for watching', 'thank you for watching',
        'thanks for watching and see you in the next video', 'see you next time', 'see you in the next video',
        'bye', 'bye bye', 'goodbye', 'please subscribe', 'subscribe to my channel', 'like and subscribe',
        'music', 'applause', 'silence', 'hmm', 'mm', 'mmm',
        'subtitles by the amaraorg community', 'transcribed by', 'subtitles made by',
    ];

    /**
     * Whether a transcript is nothing, or only what whisper makes up for no speech.
     */
    public static function is(string $text): bool
    {
        $words = preg_replace('/[^\p{L}\p{N}\s]+/u', '', mb_strtolower($text)) ?? '';
        $words = trim(preg_replace('/\s+/u', ' ', $words) ?? '');

        return $words === '' || in_array($words, self::PHRASES, true);
    }
}
