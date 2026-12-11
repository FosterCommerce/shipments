<?php

declare(strict_types=1);

namespace fostercommerce\shipments\tests\unit\services;

use fostercommerce\shipments\services\Emails;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class BlankTokenLinesTest extends TestCase
{
	private const BLANK = "\u{2063}";

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function bodies(): array
	{
		$blank = self::BLANK;

		return [
			'typed line break stays' => ['<p>Thanks,<br /><br />The team</p>', '<p>Thanks,<br /><br />The team</p>'],
			'typed empty paragraph stays' => ['<p>Hello</p><p></p><p>Bye</p>', '<p>Hello</p><p></p><p>Bye</p>'],
			'middle line' => ["<p>a<br />{$blank}<br />b</p>", '<p>a<br />b</p>'],
			'first line' => ["<p>{$blank}<br />b</p>", '<p>b</p>'],
			'last line' => ["<p>a<br />{$blank}</p>", '<p>a</p>'],
			'own paragraph' => ["<p>{$blank}</p><p>b</p>", '<p>b</p>'],
			'heading' => ["<h2>{$blank}</h2><p>b</p>", '<p>b</p>'],
			'list item' => ["<ul><li><p>{$blank}</p></li><li><p>b</p></li></ul>", '<ul><li><p>b</p></li></ul>'],
			'only list item' => ["<ul><li><p>{$blank}</p></li></ul><p>b</p>", '<p>b</p>'],
			'two on one line' => ["<p>a<br />{$blank} {$blank}<br />b</p>", '<p>a<br />b</p>'],
			'bold and italic' => ["<p>a<br /><strong><em>{$blank}</em></strong><br />b</p>", '<p>a<br />b</p>'],
			'link text' => ["<p>a<br /><a href=\"https://example.com\">{$blank}</a><br />b</p>", '<p>a<br />b</p>'],
			'next to text stays' => ["<p>Tracking: {$blank}</p>", '<p>Tracking: </p>'],
			'encoded in href' => ['<p><a href="%E2%81%A3">Track</a></p>', '<p><a href="">Track</a></p>'],
			'bold across a removed line' => ["<p><strong>Hello<br />{$blank}</strong><br />after</p>", '<p><strong>Hello</strong><br />after</p>'],
			'bold starting on a removed line' => ["<p>a<br /><strong>{$blank}<br />Bold</strong></p>", '<p>a<strong><br />Bold</strong></p>'],
			'link across a removed line' => ["<p><a href=\"https://example.com\">{$blank}<br />Track</a></p>", '<p><a href="https://example.com">Track</a></p>'],
			'heading last line' => ["<h2>Title<br />{$blank}</h2>", '<h2>Title</h2>'],
			'typed bold space stays' => ['<p>Hello<strong> </strong>world</p>', '<p>Hello<strong> </strong>world</p>'],
			'nested list emptied' => ["<ul><li><p>{$blank}</p><ul><li><p>{$blank}</p></li></ul></li></ul><p>z</p>", '<p>z</p>'],
			'typed blank after removed line' => ["<p>a<br />{$blank}<br /><br />b</p>", '<p>a<br /><br />b</p>'],
		];
	}

	#[DataProvider('bodies')]
	public function testRemovesOnlyLinesEmptiedByBlankTokens(string $html, string $expected): void
	{
		self::assertSame($expected, $this->withoutBlankTokenLines($html));
	}

	public function testManyBlankTokensOnALineKeepTheBody(): void
	{
		$line = implode(' ', array_fill(0, 20000, self::BLANK));

		// The spaces between tokens stay, since the line has text
		self::assertSame('<p>a<br /> x<br />b</p>', preg_replace('/\s+/', ' ', $this->withoutBlankTokenLines("<p>a<br />{$line} x<br />b</p>")));
	}

	private function withoutBlankTokenLines(string $html): string
	{
		$emails = (new ReflectionClass(Emails::class))->newInstanceWithoutConstructor();

		$result = (new ReflectionMethod($emails, 'withoutBlankTokenLines'))->invoke($emails, $html);
		self::assertIsString($result);

		return $result;
	}
}
