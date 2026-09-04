<?php

declare(strict_types=1);

namespace Qscmf\SseCore;

/**
 * Immutable SSE event value object.
 *
 * Represents a single parsed SSE event from the wire protocol.
 * Supports the full SSE standard: event, data (single/multi-line), id, and comments.
 */
readonly class SseEvent
{
    public function __construct(
        public string $type,
        public array $data,
        public string $raw,
        public ?string $id = null,
    ) {}

    /**
     * Parse a raw SSE block (text between `\n\n` delimiters) into an SseEvent.
     *
     * Handles:
     * - `event:` line → type (defaults to "message" per SSE standard)
     * - `data:` line(s) → parsed JSON or text fallback; multi-line data concatenated with \n
     * - `id:` line → event ID
     * - `:` comment lines → returns SseEvent with isComment() === true
     *
     * @return self|null SseEvent for valid/comment blocks, null for truly empty/unparseable blocks
     */
    public static function fromRaw(string $block): ?self
    {
        $trimmed = trim($block);
        if ($trimmed === '') {
            return null;
        }

        // Check if block is comment-only (all non-empty lines start with ':')
        $lines = explode("\n", str_replace("\r", '', $block));
        $isComment = true;
        $hasContent = false;
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $hasContent = true;
            if (!str_starts_with($line, ':')) {
                $isComment = false;
            }
        }

        if ($isComment && $hasContent) {
            return new self(type: '', data: [], raw: $block, id: null);
        }

        if (!$hasContent) {
            return null;
        }

        $type = 'message';
        $dataLines = [];
        $id = null;

        foreach ($lines as $line) {
            if ($line === '' || str_starts_with($line, ':')) {
                continue;
            }

            if (str_starts_with($line, 'event:')) {
                $type = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $dataLines[] = ltrim(substr($line, 5));
            } elseif (str_starts_with($line, 'id:')) {
                $id = trim(substr($line, 3));
            }
        }

        $rawData = implode("\n", $dataLines);
        $decoded = json_decode($rawData, true);
        // json_decode('null') returns null — indistinguishable from parse failure.
        // Treat explicit 'null' (and any non-array success) as text fallback so
        // $data stays typed as array per the spec contract.
        $data = ($decoded !== null || $rawData === 'null')
            ? (is_array($decoded) ? $decoded : ['text' => $rawData])
            : ($rawData !== '' ? ['text' => $rawData] : []);

        return new self(type: $type, data: $data, raw: $block, id: $id);
    }

    /**
     * Whether this event is an SSE comment (heartbeat).
     */
    public function isComment(): bool
    {
        return $this->type === '' && $this->data === [];
    }

    /**
     * Serialize this event back to SSE wire format.
     *
     * declarative-dsl-v3: the Python side is the authoritative source for
     * plugin_spec shape. The modify-mode fix (Python _widget_from_dict_entry)
     * ensures non-g2 widgets carry their plugin_spec correctly, so the SSE
     * relay no longer needs to normalize empty arrays (which previously caused
     * empty-list fields like transform:[] to collapse to {}).
     */
    public function frame(): string
    {
        $out = '';
        if ($this->id !== null) {
            $out .= "id: {$this->id}\n";
        }
        $out .= "event: {$this->type}\n";
        $json = json_encode($this->data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $out .= 'data: ' . ($json !== false ? $json : '{}') . "\n\n";
        return $out;
    }
}
