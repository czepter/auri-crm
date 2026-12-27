<?php

namespace App\Privacy\Support;

use App\Crm\Models\Contact;
use Illuminate\Database\QueryException;
use RuntimeException;

/** Stands in for a QueryException in the log: its message and its PDO cause carry the statement's values, a name or an address among them. */
class RetentionQueryFailed extends RuntimeException
{
    public static function from(QueryException $e, Contact $contact): self
    {
        return new self($e::class." SQLSTATE {$e->getCode()}, contact {$contact->public_id}");
    }
}
