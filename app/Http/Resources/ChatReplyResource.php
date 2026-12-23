<?php

namespace App\Http\Resources;

use App\Support\Chatbot\ChatReply;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One school-assistant reply for the app - ChatReply as it is, so the phone
 * shows what the chat window shows (docs/api.md, "School assistant").
 *
 * `type` is "table" when the reply carries a data answer's rows
 * (chatbot-rag-plan.md section 11): `summary` is the one-line summary (the
 * same as `text`), `columns` and `rows` the table - values as strings, at
 * most 500 rows - `total` the rows found and `truncated` true when there may
 * be more. A column named `is_rte` is not drawn: "1" marks that row's
 * student name with the RTE badge. Otherwise `type` is "text". `language`
 * is on every reply: the language it is written in (en, hi-Latn, hi, ...).
 *
 * @property ChatReply $resource
 */
class ChatReplyResource extends JsonResource
{
    /** Rows sent at most - the same cap the query itself has. */
    public const MAX_ROWS = 500;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $reply = $this->resource;
        $table = $reply->table;
        $isTable = is_array($table) && ($table['columns'] ?? []) !== [];

        $out = [
            'type' => $isTable ? 'table' : 'text',
            'outcome' => $reply->outcome,
            'language' => $reply->language,
            'text' => $reply->text,
            'steps' => array_values($reply->steps),
            'links' => array_values($reply->links),
            'tips' => array_values($reply->tips),
            'suggestions' => array_values($reply->suggestions),
            'related' => array_values($reply->related),
            'corrected_to' => $reply->correctedTo,
            'log_id' => $reply->logId,
            // Only an answer takes a thumbs up or down, as in the chat window.
            'can_vote' => $reply->logId !== null && $reply->outcome === ChatReply::ANSWERED,
        ];

        if ($isTable) {
            $out['summary'] = $reply->text;
            $out['columns'] = array_values(array_map('strval', $table['columns']));
            $out['rows'] = array_map(
                fn ($row) => array_values(array_map(fn ($v) => $v === null ? '' : (string) $v, (array) $row)),
                array_slice(array_values($table['rows']), 0, self::MAX_ROWS),
            );
            $out['total'] = (int) $table['total'];
            $out['truncated'] = (bool) $table['truncated'];
        }

        return $out;
    }
}
