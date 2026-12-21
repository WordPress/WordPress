<?php
/**
 * Block Serialization Parser
 *
 * @package WordPress
 */

/**
 * Class WP_Block_Parser_Block
 *
 * Holds the block structure in memory
 *
 * @since 5.0.0
 *
 * @phpstan-type Block_Attribute_Value scalar|null|array<array-key, Block_Attribute_Value>
 * @phpstan-type Parsed_Block array{
 *     blockName: string|null,
 *     attrs: array<array-key, Block_Attribute_Value>|null,
 *     innerBlocks: list<Parsed_Block>,
 *     innerHTML: string,
 *     innerContent: list<string|null>,
 *     ...
 * }
 */
class WP_Block_Parser_Block {
	/**
	 * Name of block, or `null` when the block is top-level freeform HTML content.
	 *
	 * @example "core/paragraph"
	 *
	 * @since 5.0.0
	 * @var string|null
	 */
	public $blockName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName

	/**
	 * Optional set of attributes from block comment delimiters
	 *
	 * @example null
	 * @example array( 'columns' => 3 )
	 *
	 * @since 5.0.0
	 * @var array|null
	 * @phpstan-var array<array-key, Block_Attribute_Value>|null
	 */
	public $attrs;

	/**
	 * List of inner blocks, each in the array form of this class
	 *
	 * @since 5.0.0
	 * @var array[]
	 * @phpstan-var list<Parsed_Block>
	 */
	public $innerBlocks; // phpcs:ignore WordPress.NamingConventions.ValidVariableName

	/**
	 * Resultant HTML from inside block comment delimiters
	 * after removing inner blocks
	 *
	 * @example "...Just <!-- wp:test /--> testing..." -> "Just testing..."
	 *
	 * @since 5.0.0
	 * @var string
	 */
	public $innerHTML; // phpcs:ignore WordPress.NamingConventions.ValidVariableName

	/**
	 * List of string fragments and null markers where inner blocks were found
	 *
	 * @example array(
	 *   'innerHTML'    => 'BeforeInnerAfter',
	 *   'innerBlocks'  => array( block, block ),
	 *   'innerContent' => array( 'Before', null, 'Inner', null, 'After' ),
	 * )
	 *
	 * @since 5.0.0
	 * @var array
	 * @phpstan-var list<string|null>
	 */
	public $innerContent; // phpcs:ignore WordPress.NamingConventions.ValidVariableName

	/**
	 * Constructor.
	 *
	 * Will populate object properties from the provided arguments.
	 *
	 * @since 5.0.0
	 *
	 * @param string|null $name          Name of block, or `null` for freeform HTML content.
	 * @param array|null  $attrs         Optional set of attributes from block comment delimiters.
	 * @param array[]     $inner_blocks  List of inner blocks, each in the array form of this class.
	 * @param string      $inner_html    Resultant HTML from inside block comment delimiters after removing inner blocks.
	 * @param array       $inner_content List of string fragments and null markers where inner blocks were found.
	 *
	 * @phpstan-param array<array-key, Block_Attribute_Value>|null $attrs
	 * @phpstan-param list<Parsed_Block>                           $inner_blocks
	 * @phpstan-param list<string|null>                            $inner_content
	 */
	public function __construct( $name, $attrs, $inner_blocks, $inner_html, $inner_content ) {
		$this->blockName    = $name;          // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		$this->attrs        = $attrs;
		$this->innerBlocks  = $inner_blocks;  // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		$this->innerHTML    = $inner_html;    // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		$this->innerContent = $inner_content; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
	}
}
