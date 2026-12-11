<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Compiler;

use InvalidArgumentException;

use function mb_check_encoding;
use function mb_trim;
use function preg_match;
use function rawurlencode;
use function sprintf;
use function str_contains;
use function strlen;

/**
 * Builds and validates the *only* two collection paths a Firestore document may
 * live under, per the persistence design's path-isolation rule:
 *
 *  - public:  `/artifacts/{appId}/public/data/{collection}`
 *  - private: `/artifacts/{appId}/users/{userId}/{collection}`
 *
 * Root collections are forbidden by construction — there is no factory that
 * produces one. Every path segment is validated against a strict whitelist and
 * percent-encoded, so a crafted id or collection name cannot inject extra path
 * segments (e.g. `../` traversal or a smuggled `/users/{other}`).
 */
final readonly class FirestoreScope
{
    private const string SEGMENT_PATTERN = '/^[A-Za-z0-9_-]+$/D';

    /** Firestore's own limit on a document id. */
    private const int MAX_DOCUMENT_ID_BYTES = 1500;

    /**
     * A reserved `__.*__` id; a control character (C0 or DEL); a character a URL,
     * a proxy or a path normaliser may read as structure (`\`, `?`, `#`, `%`);
     * a slash look-alike (U+2215, U+2044, U+FF0F, U+29F8); or Unicode whitespace
     * or a separator at either edge.
     */
    private const string UNSAFE_DOCUMENT_ID_PATTERN = '/^__.*__$|[\x00-\x1F\x7F\\\\?#%\x{2215}\x{2044}\x{FF0F}\x{29F8}]|^[\s\p{Z}]|[\s\p{Z}]$/suD';

    private function __construct(
        public string $path,
    ) {}

    /**
     * Scope to the shared, app-wide public collection.
     *
     * @throws InvalidArgumentException When an identifier is blank or malformed.
     */
    public static function public(string $appId, string $collection): self
    {
        return new self(sprintf(
            'artifacts/%s/public/data/%s',
            self::segment($appId, 'appId'),
            self::segment($collection, 'collection'),
        ));
    }

    /**
     * Scope to a single user's private collection.
     *
     * @throws InvalidArgumentException When an identifier is blank or malformed.
     */
    public static function private(string $appId, string $userId, string $collection): self
    {
        return new self(sprintf(
            'artifacts/%s/users/%s/%s',
            self::segment($appId, 'appId'),
            self::segment($userId, 'userId'),
            self::segment($collection, 'collection'),
        ));
    }

    /**
     * Validate a document id against Firestore's own rules, so an id can never
     * add a segment to the scoped collection: it must be valid UTF-8 of 1 to
     * {@see self::MAX_DOCUMENT_ID_BYTES} bytes, hold no `/`, not be `.` or `..`,
     * not match the reserved `__.*__`, hold no control character, no `\`, `?`,
     * `#` or `%` (so no encoded or double-encoded separator), no slash look-alike
     * (U+2215, U+2044, U+FF0F, U+29F8), and no Unicode whitespace at either edge.
     * Any other id passes (an email, `a.b`, `k:v=1`, `+`, `=`, `@`, non-ASCII),
     * returned unchanged: it is checked exactly as the caller gave it, never
     * trimmed into a different id.
     *
     * @throws InvalidArgumentException When $id breaks one of those rules.
     */
    public static function documentId(string $id): string
    {
        if (!self::isSafeDocumentId($id)) {
            throw new InvalidArgumentException(
                'Firestore document id must be 1 to 1500 bytes of valid UTF-8, hold no "/", "\\", "?", "#", "%", '
                . 'slash look-alike, control character or edge whitespace, and not be ".", "..", or a reserved '
                . '"__.*__" id.',
            );
        }

        return $id;
    }

    private static function isSafeDocumentId(string $id): bool
    {
        return (
            $id !== ''
            && strlen($id) <= self::MAX_DOCUMENT_ID_BYTES
            && $id !== '.'
            && $id !== '..'
            && !str_contains($id, '/')
            && mb_check_encoding($id, 'UTF-8')
            && preg_match(self::UNSAFE_DOCUMENT_ID_PATTERN, $id) === 0
        );
    }

    /**
     * Validate a single path segment and return it percent-encoded.
     *
     * @throws InvalidArgumentException When $value is blank or contains anything
     *                                  outside the safe segment whitelist.
     */
    private static function segment(string $value, string $label): string
    {
        $trimmed = mb_trim($value);
        if ($trimmed === '') {
            throw new InvalidArgumentException(sprintf('Firestore path segment "%s" must not be blank.', $label));
        }

        if (preg_match(self::SEGMENT_PATTERN, $trimmed) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Firestore path segment "%s" contains illegal characters; only [A-Za-z0-9_-] are allowed.',
                $label,
            ));
        }

        return rawurlencode($trimmed);
    }
}
