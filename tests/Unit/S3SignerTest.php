<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Storage\S3Signer;

/**
 * Signature Version 4 against the worked examples published in the Amazon
 * S3 API Reference ("Signature Calculations for the Authorization Header").
 */
final class S3SignerTest extends TestCase {

	private function signer(): S3Signer {
		return new S3Signer( 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1' );
	}

	private const T = 1369353600; // 2013-05-24T00:00:00Z

	private function signature( array $headers ): string {
		preg_match( '/Signature=([0-9a-f]{64})/', $headers['Authorization'], $m );
		return $m[1];
	}

	public function test_get_object_example(): void {
		$h = $this->signer()->sign( 'GET', '/test.txt', array(), array( 'Host' => 'examplebucket.s3.amazonaws.com', 'Range' => 'bytes=0-9' ), S3Signer::EMPTY_HASH, self::T );
		self::assertSame( 'f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $this->signature( $h ) );
		self::assertStringContainsString( 'SignedHeaders=host;range;x-amz-content-sha256;x-amz-date', $h['Authorization'] );
		self::assertStringContainsString( 'Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request', $h['Authorization'] );
	}

	public function test_put_object_example_with_special_characters(): void {
		$body = 'Welcome to Amazon S3.';
		$h    = $this->signer()->sign(
			'PUT',
			'/test$file.text',
			array(),
			array( 'Host' => 'examplebucket.s3.amazonaws.com', 'Date' => 'Fri, 24 May 2013 00:00:00 GMT', 'x-amz-storage-class' => 'REDUCED_REDUNDANCY' ),
			hash( 'sha256', $body ),
			self::T
		);
		self::assertSame( '44ce7dd67c959e0d3524ffac1771dfbba87d2b6b4b4e99e42034a8b803f8b072', hash( 'sha256', $body ) );
		self::assertSame( '98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd', $this->signature( $h ) );
	}

	public function test_get_bucket_lifecycle_example(): void {
		$h = $this->signer()->sign( 'GET', '/', array( 'lifecycle' => '' ), array( 'Host' => 'examplebucket.s3.amazonaws.com' ), S3Signer::EMPTY_HASH, self::T );
		self::assertSame( 'fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543', $this->signature( $h ) );
	}

	public function test_list_objects_example_query_ordering(): void {
		$h = $this->signer()->sign( 'GET', '/', array( 'prefix' => 'J', 'max-keys' => '2' ), array( 'Host' => 'examplebucket.s3.amazonaws.com' ), S3Signer::EMPTY_HASH, self::T );
		self::assertSame( '34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7', $this->signature( $h ) );
	}
}
