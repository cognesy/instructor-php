<?php declare(strict_types=1);

namespace Cognesy\Agents\Data;

use Cognesy\Messages\Message;
use Cognesy\Messages\Messages;
use InvalidArgumentException;
use SplObjectStorage;

/**
 * The distinct messages of one serialized execution, each stored once; steps refer to them by position.
 *
 * A step's input is the whole conversation so far. Written out in full for every step, a saved
 * execution grows with the square of its step count, until it no longer fits in memory.
 */
final readonly class StepMessageTable
{
    /**
     * @param list<array<array-key, mixed>> $rows
     * @param list<Message> $messages
     * @param SplObjectStorage<Message, int> $positions
     */
    private function __construct(
        private array $rows,
        private array $messages,
        private SplObjectStorage $positions,
    ) {}

    public static function forSteps(AgentStep ...$steps): self {
        $rows = [];
        $messages = [];
        /** @var SplObjectStorage<Message, int> $positions */
        $positions = new SplObjectStorage();
        $positionsById = [];
        foreach (self::messagesOf(...$steps) as $message) {
            if ($positions->offsetExists($message)) {
                continue;
            }
            $row = $message->toArray();
            $id = $message->id()->toString();
            // An id alone does not identify content: a tagged copy of a message keeps the original's id.
            $position = self::positionOfRow($row, $positionsById[$id] ?? [], $rows);
            if ($position === null) {
                $position = count($rows);
                $rows[] = $row;
                $messages[] = $message;
                $positionsById[$id][] = $position;
            }
            $positions[$message] = $position;
        }

        return new self($rows, $messages, $positions);
    }

    // ACCESSORS ///////////////////////////////////////////////////

    /** @return list<int> */
    public function positionsOf(Messages $messages): array {
        return array_values($messages->map(fn (Message $message): int => $this->positions[$message]));
    }

    /** @param list<int> $positions */
    public function messagesAt(array $positions): Messages {
        return new Messages(...array_map($this->messageAt(...), $positions));
    }

    // SERIALIZATION ///////////////////////////////////////////////

    /** @return list<array<array-key, mixed>> */
    public function toArray(): array {
        return $this->rows;
    }

    /** @param list<array<array-key, mixed>> $rows */
    public static function fromArray(array $rows): self {
        $messages = [];
        /** @var SplObjectStorage<Message, int> $positions */
        $positions = new SplObjectStorage();
        foreach ($rows as $position => $row) {
            $message = Message::fromArray($row);
            $messages[] = $message;
            $positions[$message] = $position;
        }

        return new self($rows, $messages, $positions);
    }

    // INTERNAL ////////////////////////////////////////////////////

    /** @return iterable<Message> */
    private static function messagesOf(AgentStep ...$steps): iterable {
        foreach ($steps as $step) {
            yield from $step->inputMessages()->each();
            yield from $step->outputMessages()->each();
            yield from $step->historyMessages()->each();
        }
    }

    /**
     * @param array<array-key, mixed> $row
     * @param list<int> $candidates
     * @param list<array<array-key, mixed>> $rows
     */
    private static function positionOfRow(array $row, array $candidates, array $rows): ?int {
        foreach ($candidates as $candidate) {
            if ($rows[$candidate] === $row) {
                return $candidate;
            }
        }

        return null;
    }

    private function messageAt(int $position): Message {
        return $this->messages[$position] ?? throw new InvalidArgumentException(
            "Serialized step refers to message {$position}, but its execution stores " . count($this->messages) . ' messages.',
        );
    }
}
