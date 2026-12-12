<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Domain\Operations\Models\Task;
use App\Domain\Users\Models\User;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The maintenance or cleaner ticket a person created from a photo or file in
 * a guest chat. One per attachment: a second click offers this one.
 */
class AttachmentTask extends BaseModel
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'message_attachment_id', 'conversation_id', 'task_id', 'created_by_id',
    ];

    public function attachment(): BelongsTo
    {
        return $this->belongsTo(MessageAttachment::class, 'message_attachment_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }
}
