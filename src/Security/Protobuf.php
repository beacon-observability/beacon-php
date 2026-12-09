<?php

declare(strict_types=1);

namespace Beacon\PHP\Security;

use Google\Protobuf\Descriptor;
use Google\Protobuf\Internal\DescriptorPool;
use Google\Protobuf\Internal\GPBType;
use Google\Protobuf\Internal\Message;

/** Reject truncated tags that the PHP protobuf runtime otherwise treats as EOF. */
final class Protobuf
{
    public static function decode(Message $message, string $bytes): void
    {
        $descriptor = DescriptorPool::getGeneratedPool()->getDescriptorByClassName($message::class);
        if (!$descriptor instanceof Descriptor) { $descriptor = $descriptor->getPublicDescriptor(); }
        $offset = 0;
        self::fields($bytes, $offset, strlen($bytes), $descriptor, 0);
        $message->mergeFromString($bytes);
    }

    private static function fields(string $bytes, int &$offset, int $end, ?Descriptor $descriptor, int $depth, ?int $group = null): void
    {
        if ($depth > 32) { throw new \UnexpectedValueException('Protobuf nesting limit'); }
        while ($offset < $end) {
            $tag = self::varint($bytes, $offset, $end, true);
            $number = $tag >> 3;
            $kind = $tag & 7;
            if ($number < 1 || $number > 536870911) { throw new \UnexpectedValueException('Invalid protobuf tag'); }
            if ($kind === 4) {
                if ($number !== $group) { throw new \UnexpectedValueException('Invalid protobuf group'); }
                return;
            }
            if ($kind === 0) { self::varint($bytes, $offset, $end, false); continue; }
            if ($kind === 3) { self::fields($bytes, $offset, $end, null, $depth + 1, $number); continue; }
            if ($kind === 2) {
                $length = self::varint($bytes, $offset, $end, true);
                if ($length > $end - $offset) { throw new \UnexpectedValueException('Truncated protobuf field'); }
                $field = null;
                for ($index = 0; $descriptor !== null && $index < $descriptor->getFieldCount(); ++$index) {
                    $candidate = $descriptor->getField($index);
                    if ($candidate->getNumber() === $number) { $field = $candidate; break; }
                }
                if ($field !== null && $field->getType() === GPBType::MESSAGE) {
                    self::fields($bytes, $offset, $offset + $length, $field->getMessageType(), $depth + 1);
                } else { $offset += $length; }
                continue;
            }
            $length = match ($kind) { 1 => 8, 5 => 4, default => throw new \UnexpectedValueException('Invalid protobuf wire type') };
            if ($length > $end - $offset) { throw new \UnexpectedValueException('Truncated protobuf field'); }
            $offset += $length;
        }
        if ($group !== null) { throw new \UnexpectedValueException('Unclosed protobuf group'); }
    }

    private static function varint(string $bytes, int &$offset, int $end, bool $bounded): int
    {
        $value = 0;
        for ($index = 0; $index < 10; ++$index) {
            if ($offset >= $end) { throw new \UnexpectedValueException('Truncated protobuf varint'); }
            $byte = ord($bytes[$offset++]);
            if ($index === 9 && $byte > 1) { throw new \UnexpectedValueException('Invalid protobuf varint'); }
            if ($bounded && $index >= 5 && ($byte & 127) !== 0) { throw new \UnexpectedValueException('Protobuf length/tag limit'); }
            if ($bounded) { $value |= ($byte & 127) << ($index * 7); }
            if (($byte & 128) === 0) { return $value; }
        }
        throw new \UnexpectedValueException('Invalid protobuf varint');
    }
}
