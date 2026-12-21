<?php

declare(strict_types=1);

namespace Irmmr\FlarumRtlSupport\Services;

use Flarum\Settings\SettingsRepositoryInterface;
use Irmmr\FlarumRtlSupport\Enums\AssetRuleType;
use Irmmr\FlarumRtlSupport\Interfaces\HasSettings;
use Irmmr\FlarumRtlSupport\Traits\SettingsTrait;
use Irmmr\FlarumRtlSupport\ValueObjects\AssetRule;

use function json_validate;
use function json_decode;
use function is_array;
use function array_shift;
use function preg_match;

class AssetMappingService implements HasSettings
{
    use SettingsTrait;

    /**
     * Memoized results.
     *
     * @var array<string, string>
     */
    protected array $memo = [];

    private const int MEMO_LIMIT = 128;

    /**
     * Defined rules.
     *
     * @var array<\Irmmr\FlarumRtlSupport\ValueObjects\AssetRule>|null
     */
    protected ?array $def = null;

    /**
     * class constructor.
     *
     * @param SettingsRepositoryInterface $settings
     */
    public function __construct(
        protected SettingsRepositoryInterface $settings,
    ) {}

    /**
     * Parse asset rules.
     *
     * @return array<\Irmmr\FlarumRtlSupport\ValueObjects\AssetRule>
     */
    public function parseRules(): array
    {
        $raw = $this->getSettingOption('irmmr-rtl.asset_rules', '');

        /** @var array<array{pattern: string, replace: string, type: string}> */
        $rules = match (true) {
            is_string($raw) && json_validate($raw) => (array) json_decode($raw, true),
            is_array($raw) => $raw,
            default => [] 
        };

        /** @var array<\Irmmr\FlarumRtlSupport\ValueObjects\AssetRule> */
        $packed = [];

        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }

            /** @var string|null */
            $pattern = $rule['pattern'] ?? null;

            /** @var string|null */
            $replace = $rule['replace'] ?? null;

            /** @var AssetRuleType|null */
            $type = AssetRuleType::tryFrom($rule['type'] ?? 'css');

            if ($pattern && $replace && $type) {
                $packed[] = AssetRule::from($pattern, $replace, $type);
            }
        }

        return $packed;
    }

    /**
     * Get rules.
     *
     * @return array<\Irmmr\FlarumRtlSupport\ValueObjects\AssetRule>
     */
    public function getRules(): array
    {
        return $this->def ??= $this->parseRules();
    }

    /**
     * Handle asset rules on given file
     * using simple cache.
     *
     * @param  string $file
     * @return string
     */
    public function handleRuleWithCache(string $file): string
    {
        if (isset($this->memo[$file])) {
            return $this->memo[$file];
        }

        if (count($this->memo) >= self::MEMO_LIMIT) {
            unset($this->memo[array_key_first($this->memo)]);
        }

        return $this->memo[$file] = $this->handleRule($file);
    }

    /**
     * Clear parsed rules and memo cache.
     *
     * @return void
     */
    public function clearMemo(): void
    {
        $this->memo = [];
        $this->def = null;
    }

    /**
     * Handle asset rules on given file.
     *
     * @param  string $file
     * @return string
     */
    public function handleRule(string $file): string
    {
        $rules = $this->getRules();

        if ($rules === []) {
            return $file;
        }

        $context = $this->buildContext($file);

        foreach ($rules as $rule) {
            $resolved = $this->applyRule($rule, $context);

            if ($resolved !== null) {
                return $resolved;
            }
        }

        return $file;
    }

    /**
     * Try to apply a single rule.
     *
     * Returns null if the rule does not match.
     *
     * @param  AssetRule $rule
     * @param  array{
     *   file: string,
     *   origin: string|null,
     *   path: string,
     *   query: string,
     *   fragment: string,
     *   fullWithoutQuery: string,
     *   filename: string,
     *   dirname: string,
     *   isCss: bool,
     *   isJs: bool
     * } $context
     * @return string|null
     */
    protected function applyRule(AssetRule $rule, array $context): ?string
    {
        // Auto rules apply regardless of the file extension.
        if ($rule->type === AssetRuleType::Css && !$context['isCss']) {
            return null;
        }

        if ($rule->type === AssetRuleType::Js && !$context['isJs']) {
            return null;
        }

        $rulePattern = $this->stripUrlSuffix($rule->pattern);
        $ruleReplace = $this->stripUrlSuffix($rule->replace);

        $isFullPattern = str_contains($rulePattern, '/');
        $target = $isFullPattern ? $context['fullWithoutQuery'] : $context['filename'];

        $regex = '#^' . str_replace('\*', '(.*)', preg_quote($rulePattern, '#')) . '$#i';

        if (!preg_match($regex, $target, $matches)) {
            return null;
        }

        array_shift($matches);

        $resolvedReplace = $ruleReplace;

        foreach ($matches as $match) {
            $resolvedReplace = preg_replace('/\*/', $match, $resolvedReplace, 1);
        }

        // Absolute URL replacement takes over completely.
        if (preg_match('#^(https?://|//)#i', $resolvedReplace)) {
            return $resolvedReplace . $context['query'] . $context['fragment'];
        }

        // Full-path pattern replacement returns as-is.
        if ($isFullPattern) {
            return $resolvedReplace . $context['query'] . $context['fragment'];
        }

        // Filename-only replacement keeps original dirname/origin.
        $rebuiltPath = ($context['dirname'] !== '' && $context['dirname'] !== '.')
            ? $context['dirname'] . '/' . ltrim($resolvedReplace, '/')
            : '/' . ltrim($resolvedReplace, '/');

        $final = $context['origin'] !== null
            ? $context['origin'] . $rebuiltPath
            : $rebuiltPath;

        return $final . $context['query'] . $context['fragment'];
    }

    /**
     * Build normalized file context once per request.
     *
     * @param  string $file
     * @return array{
     *   file: string,
     *   origin: string|null,
     *   path: string,
     *   query: string,
     *   fragment: string,
     *   fullWithoutQuery: string,
     *   filename: string,
     *   dirname: string,
     *   isCss: bool,
     *   isJs: bool
     * }
     */
    protected function buildContext(string $file): array
    {
        $parts = parse_url($file);

        $scheme   = $parts['scheme'] ?? null;
        $host     = $parts['host'] ?? null;
        $path     = $parts['path'] ?? '';
        $port     = isset($parts['port']) ? ':' . $parts['port'] : '';
        $query    = isset($parts['query']) ? '?' . $parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';

        $origin = null;
        if ($scheme !== null && $host !== null) {
            $origin = $scheme . '://' . $host . $port;
        }

        $fullWithoutQuery = $origin !== null ? $origin . $path : $path;
        $filename = basename($path);
        $dirname = rtrim(str_replace('\\', '/', dirname($path)), '/');

        $lowerPath = strtolower($path);
        $isCss = str_ends_with($lowerPath, '.css');
        $isJs  = str_ends_with($lowerPath, '.js');

        return [
            'file' => $file,
            'origin' => $origin,
            'path' => $path,
            'query' => $query,
            'fragment' => $fragment,
            'fullWithoutQuery' => $fullWithoutQuery,
            'filename' => $filename,
            'dirname' => $dirname,
            'isCss' => $isCss,
            'isJs' => $isJs,
        ];
    }

    /**
     * Strip url suffix.
     *
     * @param  string $value
     * @return string
     */
    private function stripUrlSuffix(string $value): string
    {
        $value = explode('?', $value, 2)[0];
        $value = explode('#', $value, 2)[0];

        return $value;
    }
}