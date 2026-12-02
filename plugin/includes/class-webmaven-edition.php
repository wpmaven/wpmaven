<?php
/**
 * Which WPMaven runs here, for the API: WPMaven from WordPress.org
 * ('wpmaven'), or the single plugin hosted and older sites run ('full'),
 * whose build writes its own name below. With what this plugin cannot do
 * itself, so the API's team never asks it here (the tool catalog reads this
 * report from the ping answer). Only this plugin's own facts: no other
 * plugin changes the report.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-webmaven-requires-agent.php';

final class WebMaven_Edition {

    /** This build: 'wpmaven', or 'full' in the single plugin's build (build.sh writes it). */
    const BUILD = 'wpmaven';

    /** 'wpmaven' or 'full'. */
    public static function name(): string {
        return self::BUILD === 'full' ? 'full' : 'wpmaven';
    }

    /** Whether this is the single plugin, which carries every ability itself. */
    public static function is_full(): bool {
        return self::name() === 'full';
    }

    /**
     * The report: which edition runs here, and the actions and commands this
     * plugin answers with REQUIRES_AGENT (none in the single plugin).
     */
    public static function report(): array {
        return [
            'edition' => self::name(),
            'requiresAgent' => self::is_full() ? [] : array_values(WebMaven_Requires_Agent::NAMES),
        ];
    }
}
