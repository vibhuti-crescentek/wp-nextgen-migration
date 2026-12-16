<?php
/**
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

/**
 * Raised for any encryption, decryption, authentication or key failure.
 * Messages never contain key material or plaintext.
 */
class CryptoException extends \RuntimeException {
}
