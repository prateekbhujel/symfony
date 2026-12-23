<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Matcher\Dumper;

use Symfony\Component\Routing\RouteCollection;

/**
 * Prefix tree of routes preserving routes order.
 *
 * @author Frank de Jonge <info@frankdejonge.nl>
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @internal
 */
class StaticPrefixCollection
{
    /**
     * @var string[]
     */
    private array $staticPrefixes = [];

    /**
     * @var string[]
     */
    private array $prefixes = [];

    /**
     * @var array[]|self[]
     */
    private array $items = [];

    private int $lastDynamicNoStatic = -1;

    private bool $indexed = true;

    /**
     * @var array<string, int>
     */
    private array $byFirstByte = [];

    public function __construct(
        private string $prefix = '/',
    ) {
    }

    public function getPrefix(): string
    {
        return $this->prefix;
    }

    /**
     * @return array[]|self[]
     */
    public function getRoutes(): array
    {
        return $this->items;
    }

    /**
     * Adds a route to a group.
     */
    public function addRoute(string $prefix, array|self $route): void
    {
        [$prefix, $staticPrefix] = $this->getCommonPrefix($prefix, $prefix);
        $this->addPreparedRoute($prefix, $staticPrefix, $route);
    }

    private function addPreparedRoute(string $prefix, string $staticPrefix, array|self $route): void
    {
        if ($this->indexed && !str_starts_with($prefix, $this->prefix)) {
            $this->indexed = false;
            $this->byFirstByte = [];
        }

        if ($this->indexed) {
            if ($prefix === $this->prefix) {
                $this->staticPrefixes[] = $staticPrefix;
                $this->prefixes[] = $prefix;
                $this->items[] = $route;

                return;
            }

            if ($this->prefix === $staticPrefix) {
                $last = \count($this->items) - 1;
                if (0 <= $last) {
                    [$commonPrefix, $commonStaticPrefix] = $this->getCommonPrefix($prefix, $this->prefixes[$last]);
                    if ($this->prefix !== $commonPrefix) {
                        $this->mergeRoute($last, $prefix, $staticPrefix, $route, $commonPrefix, $commonStaticPrefix);

                        return;
                    }
                }

                $this->lastDynamicNoStatic = \count($this->items);
                $this->staticPrefixes[] = $staticPrefix;
                $this->prefixes[] = $prefix;
                $this->items[] = $route;

                return;
            }

            if (null !== $key = $this->firstStaticKey($prefix)) {
                $i = $this->byFirstByte[$key] ?? -1;
                if ($i > $this->lastDynamicNoStatic) {
                    [$commonPrefix, $commonStaticPrefix] = $this->getCommonPrefix($prefix, $this->prefixes[$i]);
                    $this->mergeRoute($i, $prefix, $staticPrefix, $route, $commonPrefix, $commonStaticPrefix);

                    return;
                }

                $this->byFirstByte[$key] = \count($this->items);
                $this->staticPrefixes[] = $staticPrefix;
                $this->prefixes[] = $prefix;
                $this->items[] = $route;

                return;
            }
        }

        for ($i = \count($this->items) - 1; 0 <= $i; --$i) {
            [$commonPrefix, $commonStaticPrefix] = $this->getCommonPrefix($prefix, $this->prefixes[$i]);

            if ($this->prefix === $commonPrefix) {
                // the new route and a previous one have no common prefix, let's see if they are exclusive to each others

                if ($this->prefix !== $staticPrefix && $this->prefix !== $this->staticPrefixes[$i]) {
                    // the new route and the previous one have exclusive static prefixes
                    continue;
                }

                if ($this->prefix === $staticPrefix && $this->prefix === $this->staticPrefixes[$i]) {
                    // the new route and the previous one have no static prefix
                    break;
                }

                if ($this->prefixes[$i] !== $this->staticPrefixes[$i] && $this->prefix === $this->staticPrefixes[$i]) {
                    // the previous route is non-static and has no static prefix
                    break;
                }

                if ($prefix !== $staticPrefix && $this->prefix === $staticPrefix) {
                    // the new route is non-static and has no static prefix
                    break;
                }

                continue;
            }

            $this->mergeRoute($i, $prefix, $staticPrefix, $route, $commonPrefix, $commonStaticPrefix);

            return;
        }

        // No optimised case was found, in this case we simple add the route for possible
        // grouping when new routes are added.
        $idx = \count($this->items);
        $this->staticPrefixes[] = $staticPrefix;
        $this->prefixes[] = $prefix;
        $this->items[] = $route;
        $this->indexItem($idx);
    }

    private function mergeRoute(int $i, string $prefix, string $staticPrefix, array|self $route, string $commonPrefix, string $commonStaticPrefix): void
    {
        $item = $this->items[$i];
        $commonLen = \strlen($commonPrefix);

        if ($item instanceof self && $this->prefixes[$i] === $commonPrefix) {
            // the new route is a child of a previous one, let's nest it
            if ($commonLen <= \strlen($staticPrefix)) {
                $item->addPreparedRoute($prefix, $staticPrefix, $route);
            } else {
                $item->addRoute($prefix, $route);
            }
        } else {
            // the new route and a previous one have a common prefix, let's merge them
            $child = new self($commonPrefix);
            [$child->prefixes[0], $child->staticPrefixes[0]] = $commonLen <= \strlen($this->staticPrefixes[$i])
                ? [$this->prefixes[$i], $this->staticPrefixes[$i]]
                : $child->getCommonPrefix($this->prefixes[$i], $this->prefixes[$i]);
            [$child->prefixes[1], $child->staticPrefixes[1]] = $commonLen <= \strlen($staticPrefix)
                ? [$prefix, $staticPrefix]
                : $child->getCommonPrefix($prefix, $prefix);
            $child->items = [$this->items[$i], $route];
            $child->indexItem(0);
            $child->indexItem(1);

            $this->staticPrefixes[$i] = $commonStaticPrefix;
            $this->prefixes[$i] = $commonPrefix;
            $this->items[$i] = $child;
        }
    }

    private function indexItem(int $idx): void
    {
        if (!$this->indexed) {
            return;
        }

        $prefix = $this->prefixes[$idx];
        $staticPrefix = $this->staticPrefixes[$idx];

        if (!str_starts_with($prefix, $this->prefix)) {
            $this->indexed = false;
            $this->byFirstByte = [];

            return;
        }

        if ($this->prefix === $staticPrefix) {
            if ($this->prefix !== $prefix) {
                $this->lastDynamicNoStatic = $idx;
            }

            return;
        }

        if (null !== $key = $this->firstStaticKey($prefix)) {
            $this->byFirstByte[$key] = $idx;
        }
    }

    private function firstStaticKey(string $prefix): ?string
    {
        $baseLength = \strlen($this->prefix);
        if (!isset($prefix[$baseLength]) || !str_starts_with($prefix, $this->prefix)) {
            return null;
        }

        $ch = $prefix[$baseLength];
        if ('(' === $ch || \ord($ch) >= 0x80) {
            return null;
        }

        if ('\\' === $ch) {
            return isset($prefix[$baseLength + 1]) && \ord($prefix[$baseLength + 1]) < 0x80
                ? $ch.$prefix[$baseLength + 1]
                : null;
        }

        return $ch;
    }

    /**
     * Linearizes back a set of nested routes into a collection.
     */
    public function populateCollection(RouteCollection $routes): RouteCollection
    {
        foreach ($this->items as $route) {
            if ($route instanceof self) {
                $route->populateCollection($routes);
            } else {
                $routes->add(...$route);
            }
        }

        return $routes;
    }

    /**
     * Gets the full and static common prefixes between two route patterns.
     *
     * The static prefix stops at last at the first opening bracket.
     */
    private function getCommonPrefix(string $prefix, string $anotherPrefix): array
    {
        $baseLength = \strlen($this->prefix);
        $same = $prefix === $anotherPrefix;
        $end = $same ? \strlen($prefix) : min(\strlen($prefix), \strlen($anotherPrefix));
        $limit = $same ? $end : ($baseLength < $end
            ? $baseLength + strspn(substr($prefix, $baseLength) ^ substr($anotherPrefix, $baseLength), "\0")
            : $baseLength);
        $staticLength = null;

        $i = $baseLength;
        while ($i < $limit) {
            $i += strcspn($prefix, '(\\', $i, $limit - $i);
            if ($i >= $limit) {
                break;
            }
            if ('(' === $prefix[$i]) {
                $staticLength ??= $i;
                $j = 1 + $i;
                $n = 1;
                while ($j < $limit && 0 < $n) {
                    $j += strcspn($prefix, '()\\', $j, $limit - $j);
                    if ($j >= $limit) {
                        break;
                    }
                    if ('(' === $prefix[$j]) {
                        ++$n;
                    } elseif (')' === $prefix[$j]) {
                        --$n;
                    } elseif ('\\' === $prefix[$j] && ++$j === $limit) {
                        --$j;
                        break;
                    }
                    ++$j;
                }
                if (0 < $n) {
                    break;
                }
                if (!$same) {
                    if (('?' === ($prefix[$j] ?? '') || '?' === ($anotherPrefix[$j] ?? '')) && ($prefix[$j] ?? '') !== ($anotherPrefix[$j] ?? '')) {
                        break;
                    }
                    $subPattern = substr($prefix, $i, $j - $i);
                    if (!preg_match('/^\(\[[^\]]++\]\+\+\)$/', $subPattern) && !self::isFixedLength($subPattern)) {
                        // sub-patterns of variable length are not considered as common prefixes because their greediness would break in-order matching
                        break;
                    }
                }
                $i = $j;
            } elseif (++$i === $limit) {
                --$i;
                break;
            } else {
                ++$i;
            }
        }
        if (!$same && $i < $end && 0b10 === (\ord($prefix[$i]) >> 6) && preg_match('//u', $prefix.' '.$anotherPrefix)) {
            do {
                // Prevent cutting in the middle of an UTF-8 characters
                --$i;
            } while (0b10 === (\ord($prefix[$i]) >> 6));
        }

        if ($same && $i === $end) {
            return [$prefix, null === $staticLength ? $prefix : substr($prefix, 0, $staticLength)];
        }

        return [substr($prefix, 0, $i), substr($prefix, 0, $staticLength ?? $i)];
    }

    /**
     * Tells whether a sub-pattern always matches the same number of characters.
     */
    private static function isFixedLength(string $subPattern): bool
    {
        static $isProbeReliable;

        set_error_handler(self::handleError(...));

        try {
            // A lookbehind assertion compiles only when its length is bounded, and PCRE2 >= 10.43 accepts a
            // variable length of up to 255 characters. Padding the assertion with a fixed length of 256 pushes
            // any variable-length sub-pattern past that limit, on every PCRE2 version. Should a future version
            // raise the limit, the probe below stops being conclusive and no sub-pattern is merged anymore.
            if (null === $isProbeReliable) {
                $isProbeReliable = !preg_match('{(?<!(a{1,2}).{256})}', '');
            }

            return $isProbeReliable && 1 === preg_match('{(?<!'.$subPattern.'.{256})}', '');
        } finally {
            restore_error_handler();
        }
    }

    public static function handleError(int $type, string $msg): bool
    {
        return str_contains($msg, 'Compilation failed: lookbehind assertion is not fixed length')
            || str_contains($msg, 'Compilation failed: length of lookbehind assertion is not limited')
            || str_contains($msg, 'Compilation failed: branch too long in variable-length lookbehind assertion')
            || str_contains($msg, 'Compilation failed: lookbehind assertion is too long');
    }
}
