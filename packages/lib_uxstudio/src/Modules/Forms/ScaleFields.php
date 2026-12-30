<?php

namespace Ux1\UxStudio\Modules\Forms;

use Joomla\CMS\Language\Text;

\defined('_JEXEC') or die;

/**
 * The "scale" field types: star rating, NPS (0-10) and slider: definition attributes, public markup and value checks
 * in one place. Rating and NPS are native radio groups and the slider a native range input, so they work from the
 * keyboard.
 */
final class ScaleFields
{
    public const TYPES = ['rating', 'nps', 'slider'];

    /** Types whose value reads as "4 / 5". */
    public const SCORE_TYPES = ['rating', 'nps'];

    /**
     * @param array<string,mixed> $in raw field definition
     *
     * @return array<string,mixed> attributes to add to the sanitized definition
     */
    public static function attributes(string $type, array $in): array
    {
        if ($type === 'rating') {
            return ['max' => max(3, min(10, is_numeric($in['max'] ?? null) ? (int) $in['max'] : 5))];
        }
        if ($type === 'nps') {
            return ['max' => 10, 'min_label' => Fields::text($in['min_label'] ?? '', 100), 'max_label' => Fields::text($in['max_label'] ?? '', 100)];
        }
        $number = static fn (mixed $v, float $default): float => is_numeric($v) && is_finite((float) $v) && abs((float) $v) <= 1e9 ? (float) $v : $default;
        $min    = $number($in['min'] ?? null, 0.0);
        $max    = $number($in['max'] ?? null, 100.0);
        $step   = $number($in['step'] ?? null, 1.0);
        if ($max <= $min) {
            $max = $min + 100;
        }
        if ($step <= 0 || $step > $max - $min) {
            $step = min(1.0, $max - $min);
        }

        // A range input always sends a value, there is nothing to require.
        return ['min' => $min, 'max' => $max, 'step' => $step, 'required' => false];
    }

    /**
     * Is the range of a slider usable as entered? Empty values stand for the defaults 0, 100 and 1.
     *
     * @param array<string,mixed> $in raw field definition
     */
    public static function rangeIsValid(array $in): bool
    {
        $value = static fn (string $k, float $default): float => is_numeric($in[$k] ?? null) ? (float) $in[$k] : $default;
        $min   = $value('min', 0.0);
        $max   = $value('max', 100.0);
        $step  = $value('step', min(1.0, $max - $min));

        return $max > $min && $step > 0 && $step <= $max - $min && abs($min) <= 1e9 && abs($max) <= 1e9;
    }

    /**
     * @param array<string,mixed> $field sanitized definition
     * @param string              $value non-empty submitted value
     *
     * @return string|null error message
     */
    public static function validate(array $field, string $value): ?string
    {
        if (!is_numeric($value) || !is_finite((float) $value)) {
            return Text::_('UXS_FORMS_ERR_CHOICE');
        }
        $type = (string) $field['type'];
        if ($type !== 'slider') {
            $min = $type === 'rating' ? 1 : 0;

            return preg_match('/^\d{1,2}$/', $value) && (int) $value >= $min && (int) $value <= (int) $field['max'] ? null : Text::_('UXS_FORMS_ERR_CHOICE');
        }
        $number = (float) $value;
        if ($number < (float) $field['min']) {
            return Text::sprintf('UXS_FORMS_ERR_MIN', (string) $field['min']);
        }
        if ($number > (float) $field['max']) {
            return Text::sprintf('UXS_FORMS_ERR_MAX', (string) $field['max']);
        }
        $steps = ($number - (float) $field['min']) / (float) $field['step'];

        return abs($steps - round($steps)) < 1e-6 ? null : Text::_('UXS_FORMS_ERR_INVALID');
    }

    /**
     * Maximum of every answered score field, stored with the response so a later change of the field does not rewrite
     * what "4" meant.
     *
     * @param array<int,array<string,mixed>> $fields
     * @param array<string,mixed>            $values field key => submitted value
     *
     * @return array<string,int>
     */
    public static function maxima(array $fields, array $values): array
    {
        $out = [];
        foreach ($fields as $f) {
            if (\in_array($f['type'], self::SCORE_TYPES, true) && ($values[$f['key']] ?? '') !== '') {
                $out[$f['key']] = (int) $f['max'];
            }
        }

        return $out;
    }

    /** "4 / 5" for rating and NPS answers, the value as it is otherwise. */
    public static function display(array $field, string $value): string
    {
        return $value !== '' && \in_array($field['type'] ?? '', self::SCORE_TYPES, true) ? $value . ' / ' . (int) $field['max'] : $value;
    }

    /** Where the slider starts: the default value when it is a valid one, else the middle. */
    private static function sliderStart(array $field): float
    {
        $default = (string) ($field['default_value'] ?? '');
        if ($default !== '' && self::validate($field, $default) === null) {
            return (float) $default;
        }
        $min  = (float) $field['min'];
        $step = (float) $field['step'];

        return round($min + floor(((float) $field['max'] - $min) / 2 / $step) * $step, 10);
    }

    /**
     * Control of one field including its label.
     *
     * @param array<string,mixed> $f sanitized definition
     */
    public static function render(array $f, string $fid, string $labelHtml, string $describedBy, callable $e): string
    {
        $key  = $f['key'];
        $type = (string) $f['type'];
        if ($type === 'slider') {
            $start = (string) self::sliderStart($f);

            return '<label for="' . $fid . '">' . $labelHtml . '</label><div class="uxs-form__slider">'
                . '<input type="range" id="' . $fid . '" name="' . $e($key) . '" min="' . $e((string) $f['min']) . '" max="' . $e((string) $f['max']) . '" step="' . $e((string) $f['step']) . '" value="' . $e($start) . '" aria-describedby="' . $describedBy . '">'
                . '<div class="uxs-form__scale-ends"><span>' . $e((string) $f['min']) . '</span><output for="' . $fid . '" data-uxs-output>' . $e($start) . '</output><span>' . $e((string) $f['max']) . '</span></div></div>';
        }

        $stars = $type === 'rating';
        $first = $stars ? 1 : 0;
        $max   = (int) $f['max'];
        $out   = '<fieldset class="uxs-form__choices" aria-describedby="' . $describedBy . '"><legend>' . $labelHtml . '</legend>'
            . '<div class="' . ($stars ? 'uxs-form__stars' : 'uxs-form__nps') . '">';
        for ($i = $first; $i <= $max; $i++) {
            $input = '<input type="radio" id="' . $fid . '_' . $i . '" name="' . $e($key) . '" value="' . $i . '"'
                . (!empty($f['required']) && $i === $first ? ' required' : '') . ((string) $i === (string) $f['default_value'] ? ' checked' : '');
            $out .= $stars
                ? '<label class="uxs-form__star">' . $input . ' aria-label="' . $i . ' / ' . $max . '"><span aria-hidden="true">&#9733;</span></label>'
                : '<label class="uxs-form__score">' . $input . '> <span>' . $i . '</span></label>';
        }
        $out .= '</div>';
        $low  = (string) ($f['min_label'] ?? '');
        $high = (string) ($f['max_label'] ?? '');
        if ($low . $high !== '') {
            $out .= '<div class="uxs-form__scale-ends"><span>' . $e($low) . '</span><span>' . $e($high) . '</span></div>';
        }

        return $out . '</fieldset>';
    }
}
