<?php

namespace App\Models\SmartClass;

use Database\Factories\SmartClass\DocumentOpenFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One time a PDF was opened, for the E-library report
 * (docs/design/smart-class-elibrary-plan.md 6.2, Q8). user_id is the main
 * database's users.id. The same person within 30 minutes is not written
 * again (the file route checks).
 *
 * @property int $id
 * @property int $document_id
 * @property int $user_id
 * @property Carbon $opened_at
 * @property string $via web | app
 */
class DocumentOpen extends Model
{
    /** @use HasFactory<DocumentOpenFactory> */
    use HasFactory;

    public const WEB = 'web';

    public const APP = 'app';

    /** The same person opening the same PDF again within this is one open. */
    public const REPEAT_MINUTES = 30;

    public $timestamps = false;

    protected $connection = 'smartclass';

    protected $table = 'sc_document_opens';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'document_id' => 'integer',
            'user_id' => 'integer',
            'opened_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
