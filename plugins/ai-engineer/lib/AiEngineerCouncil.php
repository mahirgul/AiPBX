<?php
declare(strict_types=1);

/**
 * The two engineers confer before either of them speaks to a person.
 *
 * The engineer on duty drafts the answer and the other engineer reads it
 * first. Only when both are satisfied does the answer go out, in the voice of
 * the engineer on duty, so the person hears one engineer instead of two.
 *
 * Deliberately quiet and never fatal:
 *   - a second model that is unavailable, slow or cannot follow the format
 *     simply means the draft goes out unchanged (reviewed = false),
 *   - no relief engineer, or the same name on both sides, means no council.
 *
 * This service does not touch the database or the settings; AiEngineer passes
 * the two engineers and a callable that asks a model source.
 */

final class AiEngineerCouncil
{
    private const MAX_DRAFT = 12000;
    private const MAX_CONTEXT = 16000;
    private const MAX_NOTES = 2000;
    private const MAX_ANSWER = 12000;

    /**
     * One answer, reviewed and (if needed) settled by the other engineer.
     *
     * @param string   $question the question, verbatim
     * @param string   $context  the working context the draft was built from
     * @param string   $draft    the on-duty engineer's draft
     * @param array<string, mixed> $duty  ['name' => ..., 'source' => ...]
     * @param array<string, mixed> $other ['name' => ..., 'source' => ...]
     * @param callable $ask      fn(string $source, string $prompt): string
     *
     * @return array{text: string, duty: string, reviewer: string, reviewed: bool, agreed: bool, reconciled: bool, disagreement: string}
     */
    public static function deliberate(
        string $question,
        string $context,
        string $draft,
        array $duty,
        array $other,
        callable $ask
    ): array {
        $base = [
            'text' => $draft,
            'duty' => (string) ($duty['name'] ?? ''),
            'reviewer' => (string) ($other['name'] ?? ''),
            'reviewed' => false,
            'agreed' => false,
            'reconciled' => false,
            'disagreement' => '',
        ];

        if ($draft === '' || $base['duty'] === '' || $base['reviewer'] === ''
            || $base['duty'] === $base['reviewer']
            || !isset($other['source']) || (string) $other['source'] === '') {
            return $base;
        }

        try {
            $raw = $ask((string) $other['source'], self::reviewPrompt(
                $question, $context, $draft, $base['duty'], $base['reviewer']
            ));
        } catch (\Throwable $e) {
            return $base;
        }

        $verdict = self::parseReview((string) $raw);
        if ($verdict === null) {
            return $base;
        }

        $base['reviewed'] = true;
        if ($verdict['agree']) {
            $base['agreed'] = true;
            return $base;
        }

        $base['disagreement'] = $verdict['notes'];

        try {
            $settled = trim($ask((string) $duty['source'], self::revisionPrompt(
                $question, $context, $draft, $verdict['notes'], $verdict['answer'],
                $base['duty'], $base['reviewer']
            )));
            if ($settled !== '') {
                $base['text'] = $settled;
                $base['agreed'] = true;
                $base['reconciled'] = true;
                return $base;
            }
        } catch (\Throwable $e) {
            // Fall through to the reviewer's correction below.
        }

        if ($verdict['answer'] !== '') {
            $base['text'] = $verdict['answer'];
        }
        return $base;
    }

    /**
     * Read the reviewer's JSON (tolerating a code fence or a leading word),
     * or a plain AGREE / DISAGREE line.
     *
     * @return array{agree: bool, notes: string, answer: string}|null
     */
    public static function parseReview(string $raw): ?array
    {
        $text = trim($raw);
        if ($text === '') {
            return null;
        }
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $text, $m)) {
            $text = trim($m[1]);
        }
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $data = json_decode($m[0], true);
            if (is_array($data) && array_key_exists('agree', $data)) {
                $flag = $data['agree'];
                $agree = $flag === true || $flag === 1
                    || (is_string($flag) && in_array(strtolower(trim($flag)), ['true', 'yes', 'agree'], true));
                $notes = self::clip((string) ($data['notes'] ?? ''), self::MAX_NOTES);
                $answer = self::clip((string) ($data['answer'] ?? ''), self::MAX_ANSWER);
                return ['agree' => $agree, 'notes' => $notes, 'answer' => $answer];
            }
        }
        if (preg_match('/^\s*AGREE\b/i', $text)) {
            return ['agree' => true, 'notes' => '', 'answer' => ''];
        }
        if (preg_match('/^\s*DISAGREE\b[:\-\x{2013}]?\s*(.*)$/isu', $text, $m)) {
            return ['agree' => false, 'notes' => self::clip(trim($m[1]), self::MAX_NOTES), 'answer' => ''];
        }
        return null;
    }

    private static function reviewPrompt(
        string $question,
        string $context,
        string $draft,
        string $duty,
        string $reviewer
    ): string {
        return sprintf(<<<'TXT'
You are %1$s, the other VoIP engineer on this AiPBX phone system. %2$s is on duty and has drafted the answer below. Before it reaches a person, the two of you settle it between yourselves: the person must hear one answer, not two engineers thinking aloud.

Check %2$s's draft against the working context: is every claim supported by it, is anything important missing, and is any suggested step risky, destructive or unverified? Do not restyle the prose and do not answer the question separately.

Question:
%3$s

Working context %2$s used:
%4$s

%2$s's draft:
%5$s

Reply with JSON only.
When the draft can go out as written:
{"agree": true, "notes": "one or two sentences on why it is sound"}
When it cannot:
{"agree": false, "notes": "what is wrong or missing", "answer": "the corrected answer in %2$s's voice"}
TXT,
            $reviewer,
            $duty,
            trim($question),
            self::clip($context, self::MAX_CONTEXT),
            self::clip($draft, self::MAX_DRAFT)
        );
    }

    private static function revisionPrompt(
        string $question,
        string $context,
        string $draft,
        string $notes,
        string $correction,
        string $duty,
        string $reviewer
    ): string {
        $review = $notes !== '' ? $notes : 'The draft is not accurate or safe as written.';
        if ($correction !== '') {
            $review .= "\n\n" . $reviewer . '\'s corrected version:' . "\n" . $correction;
        }
        return sprintf(<<<'TXT'
You are %1$s, the VoIP engineer on duty. You drafted the answer below; %2$s, the other engineer, read it before it went out and did not agree:

%3$s

Settle it between you and write the final answer to the person. Keep every fact the draft got right, incorporate what %2$s is right about, and drop what neither of you can support. Do not mention the review, the reviewer, or that two engineers conferred. No greeting, no restating the question.

Question:
%4$s

Working context:
%5$s

Your draft:
%6$s

Final answer:
TXT,
            $duty,
            $reviewer,
            $review,
            trim($question),
            self::clip($context, self::MAX_CONTEXT),
            self::clip($draft, self::MAX_DRAFT)
        );
    }

    private static function clip(string $text, int $limit): string
    {
        $text = trim($text);
        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit) . '…' : $text;
    }
}
