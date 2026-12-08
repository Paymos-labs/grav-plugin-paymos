<?php

declare(strict_types=1);

/**
 * Minimal Grav framework stubs for standalone PHP unit tests of PaymosPlugin.
 * Excluded from GPM release packages via .gitattributes export-ignore.
 */

namespace RocketTheme\Toolbox\Event {
    if (!class_exists(Event::class)) {
        class Event implements \ArrayAccess
        {
            /** @var array<string, mixed> */
            private array $items;
            private bool $propagationStopped = false;

            /**
             * @param array<string, mixed> $items
             */
            public function __construct(array $items = [])
            {
                $this->items = $items;
            }

            public function stopPropagation(): void
            {
                $this->propagationStopped = true;
            }

            public function isPropagationStopped(): bool
            {
                return $this->propagationStopped;
            }

            #[\ReturnTypeWillChange]
            public function offsetExists($offset)
            {
                return array_key_exists($offset, $this->items);
            }

            #[\ReturnTypeWillChange]
            public function offsetGet($offset)
            {
                return $this->items[$offset] ?? null;
            }

            #[\ReturnTypeWillChange]
            public function offsetSet($offset, $value)
            {
                if ($offset === null) {
                    $this->items[] = $value;
                } else {
                    $this->items[$offset] = $value;
                }
            }

            #[\ReturnTypeWillChange]
            public function offsetUnset($offset)
            {
                unset($this->items[$offset]);
            }
        }
    }
}

namespace Twig {
    if (!class_exists(TwigFunction::class)) {
        class TwigFunction
        {
            public string $name;
            /** @var callable */
            public $callable;
            /** @var array<string, mixed> */
            public array $options;

            /**
             * @param callable $callable
             * @param array<string, mixed> $options
             */
            public function __construct(string $name, $callable, array $options = [])
            {
                $this->name = $name;
                $this->callable = $callable;
                $this->options = $options;
            }
        }
    }
}

namespace Grav\Common {
    if (!class_exists(Utils::class)) {
        class Utils
        {
            public static bool $nonceValid = true;
            public static string $expectedNonce = 'valid-nonce';

            public static function verifyNonce(string $nonce, string $action = 'form'): bool
            {
                return self::$nonceValid && $nonce === self::$expectedNonce && $action === 'paymos-checkout';
            }
        }
    }

    if (!class_exists(Plugin::class)) {
        abstract class Plugin
        {
            /** @var mixed */
            protected $grav;
            /** @var mixed */
            protected $config;
            private bool $admin = false;
            /** @var array<string, mixed> */
            public array $enabledEvents = [];

            /**
             * @param mixed $grav
             * @param mixed $config
             */
            public function __construct($grav = null, $config = null)
            {
                $this->grav = $grav;
                $this->config = $config;
            }

            public function isAdmin(): bool
            {
                return $this->admin;
            }

            /**
             * @param array<string, mixed> $events
             */
            public function enable(array $events): void
            {
                $this->enabledEvents = $events;
            }
        }
    }
}
