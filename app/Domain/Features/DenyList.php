<?php

namespace App\Domain\Features;

/** The safety net for features nobody wrote by hand (config/features.php `deny`): dangerous ones need the admin token, hidden ones are never listed. */
final class DenyList
{
    public static function hidden(FeatureDescriptor $feature): bool
    {
        return self::matches((array) config('features.deny.hide', []), $feature);
    }

    public static function dangerous(FeatureDescriptor $feature): bool
    {
        return self::matches((array) config('features.deny.dangerous', []), $feature);
    }

    /** The descriptor with its risk raised when the list says so (a risk is only ever raised here, never lowered). */
    public static function apply(FeatureDescriptor $feature): FeatureDescriptor
    {
        return $feature->risk !== 'dangerous' && self::dangerous($feature) ? $feature->with(['risk' => 'dangerous']) : $feature;
    }

    /** @param  list<string>  $patterns */
    private static function matches(array $patterns, FeatureDescriptor $feature): bool
    {
        // Contract operations are the app's own, reviewed code: the list is for what was found or typed in.
        if ($feature->source === 'contract' || $feature->source === 'php') {
            return false;
        }

        $haystack = mb_strtolower($feature->key.' '.$feature->label.' '.($feature->spec['path'] ?? '').' '.($feature->spec['action'] ?? ''));

        foreach ($patterns as $pattern) {
            if (str_contains($haystack, mb_strtolower($pattern))) {
                return true;
            }
        }

        return false;
    }
}
