<?php

use App\Models\Chat\Conversation;
use App\Models\Chat\DeliveryMark;
use App\Models\Chat\Event;
use App\Models\Chat\File;
use App\Models\Chat\HiddenMessage;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Models\Chat\ReadMark;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Staff chat's own database (docs/design/staff-chat-plan.md 4, 5; C1.1-C1.5):
| the `chat` connection, its eight tables made by a plain `migrate`, the models
| on it, and - in the tests - the one test database, rolled back like the
| main connection.
*/

it('points the chat connection at the one test database in the tests', function () {
    expect(config('database.connections.chat.database'))->toBe(env('DB_TEST_DATABASE', 'school_erp_test'))
        ->and(DB::connection('chat')->getDatabaseName())->toBe(DB::connection()->getDatabaseName());
});

it('makes every chat table on the chat connection with a plain migrate', function () {
    // The last two came with Phase 2: "Delete for me" and "Delivered at".
    foreach (['chat_conversations', 'chat_members', 'chat_messages', 'chat_files', 'chat_read_marks', 'chat_events', 'chat_hidden_messages', 'chat_delivery_marks'] as $table) {
        expect(Schema::connection('chat')->hasTable($table))->toBeTrue("{$table} is missing");
    }

    // Every chat migration is recorded as run, so the next migrate skips it.
    $files = collect(glob(database_path('migrations/chat/*.php')))->map(fn (string $path) => basename($path, '.php'));
    $ran = DB::table('migrations')->whereIn('migration', $files)->count();

    expect($files)->toHaveCount(8)
        ->and($ran)->toBe(8);
});

it('keeps every chat model on the chat connection', function () {
    foreach ([Conversation::class, Member::class, Message::class, File::class, ReadMark::class, Event::class, HiddenMessage::class, DeliveryMark::class] as $model) {
        expect((new $model)->getConnectionName())->toBe('chat');
    }
});

it('allows one direct chat per pair of people, whoever opens it', function () {
    expect(Conversation::directKey(9, 4))->toBe('4-9')
        ->and(Conversation::directKey(4, 9))->toBe('4-9');

    Conversation::create(['type' => 'direct', 'direct_key' => Conversation::directKey(4, 9), 'created_by' => 4]);

    expect(fn () => Conversation::create(['type' => 'direct', 'direct_key' => Conversation::directKey(9, 4), 'created_by' => 9]))
        ->toThrow(QueryException::class);

    // Groups have no key, and any number of them sit side by side.
    Conversation::create(['type' => 'group', 'title' => 'Class 6 teachers', 'created_by' => 4]);
    Conversation::create(['type' => 'group', 'title' => 'Accounts team', 'created_by' => 4]);

    expect(Conversation::where('type', 'group')->count())->toBe(2);
});

it('refuses a type that is neither direct nor group', function () {
    expect(fn () => Conversation::create(['type' => 'channel', 'created_by' => 1]))->toThrow(QueryException::class);
});

it('saves a repeated send once per sender, but never matches another sender’s message', function () {
    $chat = Conversation::create(['type' => 'group', 'title' => 'Staff room', 'created_by' => 1]);
    $uuid = '7d0b3c1e-2f4a-4b6c-9d8e-1a2b3c4d5e6f';

    Message::create(['conversation_id' => $chat->id, 'sender_id' => 1, 'body' => 'Hello', 'client_uuid' => $uuid]);

    expect(fn () => Message::create(['conversation_id' => $chat->id, 'sender_id' => 1, 'body' => 'Hello', 'client_uuid' => $uuid]))
        ->toThrow(QueryException::class);

    // The same uuid from somebody else is their own message.
    Message::create(['conversation_id' => $chat->id, 'sender_id' => 2, 'body' => 'Hi', 'client_uuid' => $uuid]);

    expect(Message::where('conversation_id', $chat->id)->count())->toBe(2);
});

it('keeps one membership row per person per chat, starting with nothing delivered or read', function () {
    $chat = Conversation::create(['type' => 'group', 'title' => 'Staff room', 'created_by' => 1]);

    $member = Member::create(['conversation_id' => $chat->id, 'user_id' => 5, 'role' => 'admin', 'joined_at' => now()])->fresh();

    expect($member->last_delivered_message_id)->toBe(0)
        ->and($member->last_read_message_id)->toBe(0)
        ->and($member->isCurrent())->toBeTrue()
        ->and($member->isAdmin())->toBeTrue();

    expect(fn () => Member::create(['conversation_id' => $chat->id, 'user_id' => 5, 'joined_at' => now()]))
        ->toThrow(QueryException::class);
});

it('writes the chat log once and never changes or removes it', function () {
    $chat = Conversation::create(['type' => 'group', 'title' => 'Staff room', 'created_by' => 1]);
    $event = Event::create(['conversation_id' => $chat->id, 'actor_id' => 1, 'event' => Event::GROUP_CREATED, 'details' => ['title' => 'Staff room']]);

    expect($event->fresh()->details)->toBe(['title' => 'Staff room'])
        ->and(fn () => $event->update(['event' => Event::RENAMED]))->toThrow(LogicException::class)
        ->and(fn () => $event->delete())->toThrow(LogicException::class);
});

it('rolls chat rows back after each test like the main database', function () {
    // The tests above each made chats; none of them is left.
    expect(Conversation::count())->toBe(0)
        ->and(Message::count())->toBe(0)
        ->and(Event::count())->toBe(0);
});
