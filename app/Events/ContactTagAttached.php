<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class ContactTagAttached
{
    use Dispatchable;
    public $contactId;
    public $tagId;
    public function __construct($contactId, $tagId)
    {
        $this->contactId = $contactId;
        $this->tagId = $tagId;
    }
}