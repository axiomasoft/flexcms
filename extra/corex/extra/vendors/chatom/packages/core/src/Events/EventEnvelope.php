<?php

declare(strict_types=1);

namespace Chatom\Events;

use Chatom\Documents\Internal\ImmutableJson;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use stdClass;

/**
 * CloudEvents 1.0 structured JSON as a value object. Actor identity and origin share one trusted ActorRef; the
 * EventEnvelopeFactory assembles an envelope, toArray() is the wire form.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class EventEnvelope
{
    /** @var list<string> */
    public const array ENVELOPE_KEYS = [
        'specversion', 'id', 'source', 'type', 'time', 'datacontenttype', 'dataschema',
        'subject', 'chatomspace', 'chatomactor', 'chatomorigin', 'chatomrevision', 'chatomposition', 'data',
    ];

    /** @param array<string, mixed> $data */
    public function __construct(
        public string $specversion,
        public string $id,
        public string $source,
        public string $type,
        public string $time,
        public string $datacontenttype,
        public string $dataschema,
        public ?string $subject,
        public string $chatomspace,
        public ?string $chatomactor,
        public string $chatomorigin,
        public ?int $chatomrevision,
        public ?int $chatomposition,
        array $data,
    ) {
        $this->data = ImmutableJson::object($data);
    }

    /** @var array<string, mixed> */
    public array $data;

    /**
     * The wire form: the absent optional attributes are left out and an empty data is the JSON object `{}`.
     *
     * @return array<string, mixed|stdClass>
     */
    public function toArray(): array
    {
        return [
            'specversion' => $this->specversion,
            'id' => $this->id,
            'source' => $this->source,
            'type' => $this->type,
            'time' => $this->time,
            'datacontenttype' => $this->datacontenttype,
            'dataschema' => $this->dataschema,
            ...($this->subject === null ? [] : ['subject' => $this->subject]),
            'chatomspace' => $this->chatomspace,
            ...($this->chatomactor === null ? [] : ['chatomactor' => $this->chatomactor]),
            'chatomorigin' => $this->chatomorigin,
            ...($this->chatomrevision === null ? [] : ['chatomrevision' => $this->chatomrevision]),
            ...($this->chatomposition === null ? [] : ['chatomposition' => $this->chatomposition]),
            'data' => $this->data === [] ? (object) [] : $this->data,
        ];
    }

    /**
     * The shared copy of a full payload: the viewer fields of the family are dropped.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function sharedData(EventFamily $family, array $data): array
    {
        $shared = [];

        foreach ($data as $key => $value) {
            if (in_array($key, $family->viewerFields, true)) {
                continue;
            }

            $shared[$key] = $value;
        }

        return $shared;
    }
}
