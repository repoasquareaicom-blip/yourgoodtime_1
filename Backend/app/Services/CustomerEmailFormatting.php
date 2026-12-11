<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class CustomerEmailFormatting
{
    public const RULES = [
        'body_styles' => ['nullable', 'array', 'list', 'max:1000'],
        'body_styles.*' => ['required', 'array:start,end,bold,italic,size,color'],
        'body_styles.*.start' => ['required', 'integer', 'min:0'],
        'body_styles.*.end' => ['required', 'integer', 'min:1'],
        'body_styles.*.bold' => ['sometimes', 'boolean'],
        'body_styles.*.italic' => ['sometimes', 'boolean'],
        'body_styles.*.size' => ['sometimes', 'integer', 'between:10,48'],
        'body_styles.*.color' => ['sometimes', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
    ];

    public function validateRanges(string $body, array $styles): void
    {
        $end = 0;
        $length = mb_strlen($body);
        foreach ($styles as $range) {
            if ($range['start'] < $end || $range['end'] <= $range['start'] || $range['end'] > $length) {
                throw ValidationException::withMessages(['body_styles' => 'The message contains invalid formatting ranges.']);
            }
            $end = $range['end'];
        }
    }

    public function personalize(string $body, array $styles, array $replacements): array
    {
        if ($styles === []) {
            return ['body' => strtr($body, $replacements), 'styles' => []];
        }

        $this->validateRanges($body, $styles);
        $sourceMarks = array_fill(0, mb_strlen($body), []);
        foreach ($styles as $range) {
            $marks = array_diff_key($range, ['start' => true, 'end' => true]);
            for ($offset = (int) $range['start']; $offset < $range['end']; $offset++) {
                $sourceMarks[$offset] = $marks;
            }
        }

        $renderedBody = '';
        $outputMarks = [];
        $offset = 0;
        foreach (preg_split('/(@[A-Za-z][A-Za-z0-9_]*@)/', $body, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
            $length = mb_strlen($part);
            if (array_key_exists($part, $replacements)) {
                $value = $replacements[$part];
                $renderedBody .= $value;
                array_push($outputMarks, ...array_fill(0, mb_strlen($value), $sourceMarks[$offset]));
            } else {
                $renderedBody .= $part;
                array_push($outputMarks, ...array_slice($sourceMarks, $offset, $length));
            }
            $offset += $length;
        }

        $ranges = [];
        $previous = [];
        foreach ($outputMarks as $offset => $marks) {
            if ($marks !== $previous && $marks !== []) {
                $ranges[] = ['start' => $offset, 'end' => $offset + 1, ...$marks];
            } elseif ($marks !== []) {
                $ranges[array_key_last($ranges)]['end'] = $offset + 1;
            }
            $previous = $marks;
        }

        return ['body' => $renderedBody, 'styles' => $ranges];
    }

    public function html(string $body, array $styles): string
    {
        $html = '';
        $offset = 0;
        foreach ($styles as $range) {
            $html .= nl2br(e(mb_substr($body, $offset, $range['start'] - $offset)), false);
            $text = nl2br(e(mb_substr($body, $range['start'], $range['end'] - $range['start'])), false);
            $css = [];
            if (! empty($range['bold'])) {
                $css[] = 'font-weight:bold';
            }
            if (! empty($range['italic'])) {
                $css[] = 'font-style:italic';
            }
            if (isset($range['size'])) {
                $css[] = 'font-size:'.(int) $range['size'].'px';
            }
            if (isset($range['color'])) {
                $css[] = 'color:'.$range['color'];
            }
            $html .= '<span style="'.e(implode(';', $css)).'">'.$text.'</span>';
            $offset = $range['end'];
        }

        return $html.nl2br(e(mb_substr($body, $offset)), false);
    }
}
