<?php

namespace App\Services\Chatbot\Ai;

/**
 * The JSON object in a model's reply. Many models - free ones especially -
 * ignore "answer in JSON" and wrap it in ``` fences or a sentence, so: strip
 * the fences, take the first balanced {...}, decode it. Anything else is
 * null - "no answer", never a guess.
 */
final class JsonReply
{
    /** @return ?array<mixed> */
    public static function decode(?string $text): ?array
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        $text = (string) preg_replace('/```(?:json)?/i', '', $text);
        $start = strpos($text, '{');

        if ($start === false) {
            return null;
        }

        $depth = 0;
        $inString = false;
        $escaped = false;
        $length = strlen($text);

        for ($i = $start; $i < $length; $i++) {
            $char = $text[$i];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($char === '"') {
                $inString = true;
            } elseif ($char === '{') {
                $depth++;
            } elseif ($char === '}' && --$depth === 0) {
                $json = json_decode(substr($text, $start, $i - $start + 1), true);

                return is_array($json) ? $json : null;
            }
        }

        return null;
    }
}
