<?php
/**
 * "String translation" hides strings of posts that are not shown in the selected language.
 *
 * @package LingoCanvas
 */

declare(strict_types=1);

namespace LingoCanvas\Tests\Storage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use LingoCanvas\Storage\SourceRepository;
use LingoCanvas\Tests\Doubles\FakeWpdb;

#[CoversClass( SourceRepository::class )]
final class VisibleStringsFilterTest extends TestCase {

	private const KEY = '_lingocanvas_visible_de';

	private const CLAUSE = '(NOT EXISTS (SELECT 1 FROM wp_lingocanvas_occurrences ov0 WHERE ov0.source_id = s.id)'
		. ' OR EXISTS (SELECT 1 FROM wp_lingocanvas_occurrences ov WHERE ov.source_id = s.id'
		. " AND (ov.object_type <> 'post' OR ov.object_id IS NULL"
		. ' OR EXISTS (SELECT 1 FROM wp_postmeta pm WHERE pm.post_id = ov.object_id'
		. " AND pm.meta_key = '_lingocanvas_visible_de' AND pm.meta_value = '1'))))";

	private FakeWpdb $db;

	protected function setUp(): void {
		$this->db        = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->db;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	/**
	 * @param array<string, mixed> $args Extra filters.
	 * @return list<string> Executed SQL.
	 */
	private function queries( array $args ): array {
		$this->db->queries = array();

		( new SourceRepository() )->paginate( array_merge( array( 'locale' => 'de' ), $args ) );

		return $this->db->queries;
	}

	public function testKeyAddsClauseToCountAndItemsWithParamsInOrder(): void {
		$queries = $this->queries(
			array(
				'visible_meta_key' => self::KEY,
				'status'           => 'missing',
				'type'             => SourceRepository::TYPE_LINK,
			)
		);

		$this->assertCount( 2, $queries );

		foreach ( $queries as $sql ) {
			$this->assertStringContainsString( self::CLAUSE, $sql );
			// Parameters of the next block stay in their places.
			$this->assertStringContainsString( "o6.attribute_name = 'href'", $sql );
			$this->assertStringContainsString( "t.target_locale = 'de'", $sql );
		}

		$this->assertStringContainsString( 'LIMIT 20 OFFSET 0', $queries[1] );
	}

	public function testClauseFollowsGlobalScope(): void {
		$sql = $this->queries(
			array(
				'visible_meta_key' => self::KEY,
				'scope'            => SourceRepository::SCOPE_GLOBAL,
			)
		)[0];

		$this->assertStringContainsString( "o.object_type = 'post') <> 1 AND " . self::CLAUSE, $sql );
	}

	public function testSearchPathIsFilteredToo(): void {
		$sql = $this->queries(
			array(
				'visible_meta_key' => self::KEY,
				'search'           => 'x',
			)
		)[0];

		$this->assertStringContainsString( self::CLAUSE, $sql );
	}

	public function testWithoutKeyOrForAnyAndObjectScopeThereIsNoFilter(): void {
		$cases = array(
			array(),
			array( 'visible_meta_key' => '' ),
			array(
				'visible_meta_key' => self::KEY,
				'scope'            => SourceRepository::SCOPE_ANY,
			),
			array(
				'visible_meta_key' => self::KEY,
				'scope'            => SourceRepository::SCOPE_OBJECT,
				'object_id'        => 5,
			),
		);

		foreach ( $cases as $args ) {
			foreach ( $this->queries( $args ) as $sql ) {
				$this->assertStringNotContainsString( 'wp_postmeta', $sql );
				$this->assertStringNotContainsString( 'ov0', $sql );
			}
		}
	}

	public function testAnyScopeProducesTheSameSqlAsWholeSite(): void {
		$this->assertSame( $this->queries( array() ), $this->queries( array( 'scope' => SourceRepository::SCOPE_ANY ) ) );
	}
}
