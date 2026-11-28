<?php

namespace App\Services\Letters;

use InvalidArgumentException;

/** The values that fill one document, and the splitting of template text into styled runs. */
final class LetterValues
{
    /**
     * @param  array<string, string>  $values  field name => printed text
     * @param  list<string>  $optional  fields that may be empty; they then print nothing at all
     */
    public function __construct(private array $values, private array $optional = []) {}

    public function get(string $field): string
    {
        return $this->values[$field] ?? '';
    }

    /**
     * Only the template is parsed: a value containing "**" or "{{...}}" is printed exactly as typed.
     * An unknown field, or an empty one that is not optional, throws: a document is complete or it is not made.
     *
     * @return list<array{text: string, bold: bool, nowrap: bool}>
     */
    public function runs(string $template): array
    {
        $runs = [];
        $bold = false;
        $parts = preg_split('/(\*\*|\{\{[a-z0-9_.]+\}\})/', $template, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        foreach ($parts as $part) {
            if ($part === '**') {
                $bold = ! $bold;

                continue;
            }
            if (! preg_match('/^\{\{([a-z0-9_.]+)\}\}$/', $part, $match)) {
                $runs[] = ['text' => $part, 'bold' => $bold, 'nowrap' => false];

                continue;
            }
            $field = $match[1];
            if ($this->get($field) !== '') {
                $runs[] = ['text' => $this->get($field), 'bold' => $bold, 'nowrap' => $field === 'employee.cnic'];
            } elseif (! in_array($field, $this->optional, true)) {
                throw new InvalidArgumentException("No value for the letter field {$field}.");
            }
        }

        return $runs;
    }
}
