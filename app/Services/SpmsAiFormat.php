<?php

namespace App\Services;

/** Response formats constrain structure. Laravel still validates values, IDs and evidence. */
final class SpmsAiFormat
{
    public static function evidence(bool $verifyCount): array
    {
        $fields = [
            'summary' => ['type' => 'string'],
            'statement' => ['type' => ['string', 'null']],
            'supported' => ['type' => 'boolean'],
            'satisfies_target' => ['type' => 'boolean'],
            'target_assessment' => ['type' => 'string'],
            'source_excerpts' => ['type' => 'array', 'items' => ['type' => 'string']],
            'limitations' => ['type' => ['string', 'null']],
        ];
        if ($verifyCount) {
            $fields['verified_completed_value'] = ['type' => ['number', 'null']];
            $fields['reported_quantity_supported'] = ['type' => 'boolean'];
        }

        return self::format('mov_findings', $fields);
    }

    public static function planning(): array
    {
        $text = ['type' => 'string'];
        $optionalText = ['type' => ['string', 'null']];
        $optionalNumber = ['type' => ['number', 'null']];
        $office = self::object([
            'office_id' => ['type' => 'integer'],
            'reason' => $text,
            'allocation_percentage' => $optionalNumber,
            'allocated_target_value' => $optionalNumber,
        ]);
        $person = self::object([
            'user_id' => ['type' => 'integer'],
            'quantity' => $optionalNumber,
            'reason' => $text,
        ]);
        $target = self::object([
            'source_layout' => ['type' => 'string', 'enum' => ['program_outcome', 'mfo_pap', 'other']],
            'goal_hierarchy' => self::object([
                'category' => $optionalText,
                'category_weight' => $optionalNumber,
                'goal_title' => $optionalText,
                'goal_weight' => $optionalNumber,
                'objective' => $optionalText,
            ]),
            'program' => $optionalText,
            'program_outcome' => $optionalText,
            'title' => $text,
            'success_indicator' => $text,
            'target_value' => $optionalNumber,
            'unit_of_measure' => $optionalText,
            'weight' => $optionalNumber,
            'weight_reason' => $optionalText,
            'deadline' => $optionalText,
            'source_excerpt' => $text,
            'source_responsibility' => $optionalText,
            'required_mov' => $optionalText,
            'cd_only' => ['type' => 'boolean'],
            'classification_reason' => $text,
            'suggested_offices' => ['type' => 'array', 'items' => $office],
            'suggested_people' => ['type' => 'array', 'items' => $person],
        ]);

        return self::format('planning_targets', [
            'summary' => $text,
            'warnings' => $optionalText,
            'targets' => ['type' => 'array', 'items' => $target],
        ]);
    }

    public static function draftRatings(): array
    {
        $score = ['type' => ['number', 'null']];

        return self::format('draft_pcr_ratings', [
            'rows' => ['type' => 'array', 'items' => self::object([
                'key' => ['type' => 'string'],
                'q' => $score, 'e' => $score, 't' => $score,
                'reason' => ['type' => 'string'],
            ])],
        ]);
    }

    private static function format(string $name, array $fields): array
    {
        return ['type' => 'json_schema', 'name' => $name, 'strict' => true, 'schema' => self::object($fields)];
    }

    private static function object(array $fields): array
    {
        return ['type' => 'object', 'properties' => $fields, 'required' => array_keys($fields), 'additionalProperties' => false];
    }
}
