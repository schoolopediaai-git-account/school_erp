<?php

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One chat: two people (direct) or a group (docs/design/staff-chat-plan.md
 * 5.1). Lives in the chat database - every person in it is the main
 * database's users.id as a plain number, never a relation across the two
 * (plan 4.2). Names and photos come from App\Services\Chat\ChatPeople.
 *
 * @property int $id
 * @property string $type direct | group
 * @property ?string $title
 * @property ?string $photo_path
 * @property ?string $direct_key "smallerUserId-biggerUserId" for a direct chat
 * @property bool $only_admins_send
 * @property int $created_by
 * @property ?int $last_message_id
 * @property ?Carbon $last_message_at
 */
class Conversation extends Model
{
    public const DIRECT = 'direct';

    public const GROUP = 'group';

    protected $connection = 'chat';

    protected $table = 'chat_conversations';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'only_admins_send' => 'boolean',
            'created_by' => 'integer',
            'last_message_id' => 'integer',
            'last_message_at' => 'datetime',
        ];
    }

    /** The key that keeps two people to one direct chat, whichever of them opens it. */
    public static function directKey(int $a, int $b): string
    {
        return min($a, $b).'-'.max($a, $b);
    }

    public function isGroup(): bool
    {
        return $this->type === self::GROUP;
    }

    /** @return HasMany<Member, $this> everybody who is or was in it */
    public function members(): HasMany
    {
        return $this->hasMany(Member::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** @return HasMany<Event, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }
}
