<?php

declare(strict_types=1);

namespace TuskPress\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use Tusk\Contracts\Attributes\Service;
use TuskPress\Domain\Option\Option;

/**
 * MySqlOptionRepository — Manages wp_options (site settings).
 * Includes in-memory cache to reduce repeated queries.
 */
#[Service(scope: 'request')]
class MySqlOptionRepository
{
    /** @var array<string, mixed> */
    private array $cache = [];

    public function __construct(private readonly EntityManagerInterface $em) {}

    public function get(string $name, mixed $default = false): mixed
    {
        if (array_key_exists($name, $this->cache)) {
            return $this->cache[$name];
        }

        $option = $this->em->getRepository(Option::class)->findOneBy(['name' => $name]);

        if (!$option) {
            return $default;
        }

        $value = $this->decodeValue($option->getValue());

        $this->cache[$name] = $value;
        return $value;
    }

    public function set(string $name, mixed $value, bool $autoload = true): void
    {
        if (is_object($value)) {
            throw new \InvalidArgumentException('Option values cannot be arbitrary PHP objects.');
        }

        $serialized = is_array($value)
            ? json_encode($value, JSON_THROW_ON_ERROR)
            : (string) $value;
        $autoloadStr = $autoload ? 'yes' : 'no';

        $option = $this->em->getRepository(Option::class)->findOneBy(['name' => $name]);

        if ($option) {
            $option->setValue($serialized);
            $option->setAutoload($autoloadStr);
        } else {
            $option = new Option($name, $serialized, $autoloadStr);
            $this->em->persist($option);
        }

        $this->em->flush();
        $this->cache[$name] = $value;
    }

    public function exists(string $name): bool
    {
        if (array_key_exists($name, $this->cache)) {
            return true;
        }

        $count = $this->em->getRepository(Option::class)->count(['name' => $name]);
        return $count > 0;
    }

    public function delete(string $name): void
    {
        $option = $this->em->getRepository(Option::class)->findOneBy(['name' => $name]);
        if ($option) {
            $this->em->remove($option);
            $this->em->flush();
        }
        unset($this->cache[$name]);
    }

    /**
     * Preloads all options with autoload=yes (executed on bootstrap).
     */
    public function preloadAutoload(): void
    {
        /** @var Option[] $options */
        $options = $this->em->getRepository(Option::class)->findBy(['autoload' => 'yes']);

        foreach ($options as $option) {
            $this->cache[$option->getName()] = $this->decodeValue($option->getValue());
        }
    }

    private function decodeValue(string $raw): mixed
    {
        $trimmed = ltrim($raw);
        if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
            try {
                return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                // Fall through to legacy check / plain string
            }
        }

        if ($raw === 'b:0;') {
            return false;
        }

        if (preg_match('/\A(?:b:1;|i:-?\d+;|d:[^;]+;|s:\d+:".*";|a:\d+:\{.*\}|N;)\z/s', $raw) === 1) {
            $unserialized = @unserialize($raw, ['allowed_classes' => false]);
            if ($unserialized !== false && !$this->containsIncompleteClass($unserialized)) {
                return $unserialized;
            }
        }

        return $raw;
    }

    private function containsIncompleteClass(mixed $value): bool
    {
        if ($value instanceof \__PHP_Incomplete_Class) {
            return true;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->containsIncompleteClass($item)) {
                    return true;
                }
            }
        }

        return false;
    }
}
