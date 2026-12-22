<?php

namespace Stats4sd\OdkLink\Core\Tests\Architecture;

/**
 * Finds the calls through which package code could write a host model's class name into a polymorphic type
 * column. Whether a variable holds a host model cannot be known statically, so the rule is stricter than the
 * design's: the calls are not allowed at all, and a polymorphic "many" relation may only name a package model.
 */
class MorphUsage
{
    /** Relations that would let a host model become the polymorphic child or pivot of a package row. */
    private const array FORBIDDEN_CALLS = ['associate', 'dissociate', 'getMorphClass', 'morphOne', 'morphToMany', 'morphedByMany'];

    /** The package models that have a polymorphic parent: texts and operations. */
    private const array MORPH_MANY_TARGETS = ['Text::class', 'Operation::class'];

    /** @return list<string> */
    public static function violations(string $source): array
    {
        $violations = [];
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (! is_array($token)) {
                $code .= $token;

                continue;
            }

            if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= $token[1];
        }

        foreach (self::FORBIDDEN_CALLS as $method) {
            if (preg_match('/(->|::)\s*' . $method . '\s*\(/', $code)) {
                $violations[] = "calls {$method}()";
            }
        }

        preg_match_all('/->\s*morphMany\s*\(\s*([^,)]+)/', $code, $morphManyCalls);

        foreach ($morphManyCalls[1] as $related) {
            if (! in_array(trim($related), self::MORPH_MANY_TARGETS, true)) {
                $violations[] = 'morphMany() to ' . trim($related);
            }
        }

        return $violations;
    }
}
