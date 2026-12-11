<?php

namespace App\Imports;

use App\Models\Ticket;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\OnEachRow;
use Maatwebsite\Excel\Imports\HeadingRowFormatter;
use Maatwebsite\Excel\Row;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

class TicketsImport implements OnEachRow
{
    private const REQUIRED_HEADINGS = ['ticket_reference', 'ticket_holder_email'];
    private const FIELDS = ['ticket_reference', 'ticket_holder_name', 'ticket_holder_email', 'ticket_source'];

    private array $tickets = [];
    private array $errors = [];
    private array $seen = [];
    private array $headings = [];
    private int $sheet = 0;

    public function __construct(private int $conferenceId, private int $adminId, private bool $isCsv)
    {
    }

    public function onRow(Row $spreadsheetRow): void
    {
        $number = $spreadsheetRow->getIndex();
        $row = $spreadsheetRow->toCollection(null, false, false);
        if ($number === 1) {
            ++$this->sheet;
            $this->headings = HeadingRowFormatter::format($row->all());
        }

        if ($this->isBlank($row)) {
            return;
        }

        $prefix = $this->sheet === 1 ? '' : "sheets.{$this->sheet}.";
        $headingKey = $prefix.'headings';
        if (isset($this->errors[$headingKey])) {
            return;
        }

        $missing = array_diff(self::REQUIRED_HEADINGS, $this->headings);
        if ($missing) {
            $this->errors[$headingKey][] = 'Missing required headings: '.implode(', ', $missing).'.';
            return;
        }

        if ($number === 1) {
            foreach ($this->headings as $index => $heading) {
                if (in_array($heading, self::FIELDS, true)
                    && array_search($heading, $this->headings, true) !== $index) {
                    $this->errors[$headingKey][] = "Duplicate heading: {$heading}.";
                    return;
                }
            }

            return;
        }

        $values = [];
        foreach (self::FIELDS as $field) {
            $column = array_search($field, $this->headings, true);
            $values[$field] = $column === false ? null : $row->get($column);
        }

        $key = $prefix."rows.{$number}";
        $reference = $values['ticket_reference'];
        if (! $this->isCsv && (is_int($reference) || is_float($reference))) {
            if (abs($reference) >= 1e15) {
                $this->errors[$key.'.ticket_reference'][] = "Row {$number}: Store long ticket references as text to preserve every digit.";
                return;
            }

            $column = array_search('ticket_reference', $this->headings, true);
            $coordinate = Coordinate::stringFromColumnIndex($column + 1).$number;
            $worksheet = $spreadsheetRow->getDelegate()->getWorksheet();
            $format = $worksheet->getStyle($coordinate)->getNumberFormat()->getFormatCode();
            if ($reference >= 0 && floor($reference) === (float) $reference && preg_match('/^0{2,}$/D', $format)) {
                $values['ticket_reference'] = str_pad((string) $reference, strlen($format), '0', STR_PAD_LEFT);
            }
        }

        $source = $values['ticket_source'] === null ? null : (string) $values['ticket_source'];
        $values = [
            'ticket_reference' => trim((string) $values['ticket_reference']),
            'ticket_holder_name' => (string) $values['ticket_holder_name'],
            'ticket_holder_email' => strtolower(trim((string) $values['ticket_holder_email'])),
            'ticket_source' => $source === '' ? null : $source,
        ];
        $validator = Validator::make($values, [
            'ticket_reference' => ['required', 'string', 'max:255'],
            'ticket_holder_name' => ['string', 'max:255'],
            'ticket_holder_email' => ['required', 'email', 'max:255'],
            'ticket_source' => ['nullable', 'string', 'max:255'],
        ]);
        foreach ($validator->errors()->getMessages() as $field => $messages) {
            foreach ($messages as $message) {
                $this->errors["{$key}.{$field}"][] = "Row {$number}: {$message}";
            }
        }

        $reference = $values['ticket_reference'];
        if ($reference !== '' && isset($this->seen[$reference])) {
            $this->errors["{$key}.ticket_reference"][] = "Row {$number}: This ticket reference is repeated in the uploaded file.";
        }
        $this->seen[$reference] = true;
        $this->tickets[$key] = $values;
    }

    public function persist(): void
    {
        $errors = $this->errors;
        if ($this->tickets === [] && $errors === []) {
            $errors['file'][] = 'The spreadsheet must contain at least one ticket data row.';
        }

        DB::transaction(function () use ($errors) {
            $new = [];
            $matchedIds = [];
            foreach ($this->tickets as $key => $values) {
                if (isset($errors[$key.'.ticket_reference'])) {
                    continue;
                }
                $existing = Ticket::where('ticket_reference', $values['ticket_reference'])->first();

                if ($existing === null) {
                    $new[$key] = $values;
                    continue;
                }

                $conflict = $this->conflict($existing, $values, $matchedIds);
                if ($conflict !== null) {
                    $errors[$key.'.ticket_reference'][] = $this->rowMessage($key, $conflict);
                }
                $matchedIds[$existing->id] = true;
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            foreach ($new as $key => $values) {
                $reference = ['ticket_reference' => $values['ticket_reference']];
                try {
                    $ticket = Ticket::createOrFirst($reference, $values + [
                        'conference_id' => $this->conferenceId,
                        'status' => 'unused',
                        'imported_by' => $this->adminId,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    // Use a current read when an earlier lookup established a transaction snapshot.
                    $ticket = Ticket::where($reference)->lockForUpdate()->first();
                }

                $conflict = $ticket === null
                    ? 'This ticket reference was inserted concurrently. Retry the upload.'
                    : $this->conflict($ticket, $values, $matchedIds);
                if ($conflict !== null) {
                    throw ValidationException::withMessages([
                        $key.'.ticket_reference' => $this->rowMessage($key, $conflict),
                    ]);
                }
                $matchedIds[$ticket->id] = true;
            }
        }, 3);
    }

    private function conflict(Ticket $ticket, array $values, array $matchedIds): ?string
    {
        if (isset($matchedIds[$ticket->id])) {
            return 'This ticket reference is repeated in the uploaded file.';
        }
        if ((int) $ticket->conference_id !== $this->conferenceId) {
            return 'This ticket reference already belongs to another conference.';
        }
        if ($ticket->ticket_holder_name !== $values['ticket_holder_name']
            || strtolower(trim($ticket->ticket_holder_email)) !== $values['ticket_holder_email']
            || ($ticket->ticket_source === '' ? null : $ticket->ticket_source) !== $values['ticket_source']) {
            return 'This ticket reference already exists with different attendee or ticket details.';
        }

        return null;
    }

    private function isBlank(Collection $row): bool
    {
        return $row->every(fn ($value) => $value === null || (is_string($value) && trim($value) === ''));
    }

    private function rowMessage(string $key, string $message): string
    {
        $row = str($key)->afterLast('.');

        return "Row {$row}: {$message}";
    }
}
