<?php

declare(strict_types=1);

namespace Atannex\Matrix\Events;

use Atannex\Matrix\Actor;
use Atannex\Matrix\Contracts\MatrixEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\SerializesAndRestoresModelIdentifiers;

/**
 * Base of every matrix event. $subject is the item engaged with, $actor who
 * did it, $record the row written (reaction, comment, …) when there is one.
 */
abstract class Engagement implements MatrixEvent
{
    use SerializesAndRestoresModelIdentifiers;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly Model $subject,
        public readonly Actor $actor,
        public readonly ?Model $record = null,
        public readonly array $context = [],
    ) {}

    abstract public function signal(): string;

    /**
     * Queued listeners and broadcasts store the models as references (and
     * the actor without personal data, see Actor::__serialize).
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'subject' => $this->getSerializedPropertyValue($this->subject),
            'actor' => $this->actor,
            'record' => $this->getSerializedPropertyValue($this->record),
            'context' => $this->context,
        ];
    }

    /**
     * Restored here, in the class that declares the readonly properties:
     * PHP 8.3 refuses to initialise them from a subclass or by reflection.
     *
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        $this->subject = $this->getRestoredPropertyValue($data['subject']);
        $this->actor = $data['actor'];
        $this->record = $this->getRestoredPropertyValue($data['record']);
        $this->context = $data['context'];
    }

    public function positive(): bool
    {
        return true;
    }
}
