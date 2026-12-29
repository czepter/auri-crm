<?php

namespace App\Engagement\Models;

use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * The Message-ID of an inbound mail the DSGVO erasure deleted, kept as a hash
 * so the mailbox poll does not file the same mail again while it still sits
 * in the IMAP folder.
 */
class ErasedInboundMessage extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['message_id_hash'];

    public static function hash(string $messageId): string
    {
        return hash('sha256', $messageId);
    }
}
