<?php
/**
 * Pipeline — the code the golden corpus does NOT cover.
 *
 * The corpus certifies stages 3-8 and 10 (it deliberately skips `#include`, because fetching a
 * template is a host concern and the corpus is host-free). Everything the pipeline adds on top of
 * the primitives therefore needs its own tests: the include seam, the guards that keep a naive host
 * from hanging, scope isolation, and the two host hooks.
 *
 * @package Spintax\Tests
 */

declare(strict_types=1);

namespace Spintax\Tests;

use PHPUnit\Framework\TestCase;
use Spintax\Core\Engine\Parser;
use Spintax\Core\Render\Pipeline;
use Spintax\Core\Render\RenderContext;

final class PipelineTest extends TestCase {

	/**
	 * A parser that always takes the first option — renders become reproducible.
	 */
	private function parser(): Parser {
		return new Parser( static fn( int $min, int $max ): int => $min );
	}

	/**
	 * @param array<string, string> $templates Name => raw source.
	 * @param array<string, string> $globals   Host-wide variables.
	 */
	private function pipeline( array $templates, array $globals = array() ): Pipeline {
		return new Pipeline(
			$this->parser(),
			$globals,
			static fn( string $name ): ?string => $templates[ $name ] ?? null
		);
	}

	public function test_include_is_spun_in_its_own_right(): void {
		$p   = $this->pipeline( array( 'partial' => 'inner {a|b}' ) );
		$out = trim( $p->render( "outer\n#include \"partial\"", array(), null, '', false ) );

		$this->assertSame( "outer\ninner a", $out );
	}

	public function test_child_inherits_globals_and_runtime_but_not_the_parents_set_locals(): void {
		$p = $this->pipeline(
			array( 'child' => 'g=%g% r=%r% local=%local%' ),
			array( 'g' => 'GLOBAL' )
		);

		$out = trim(
			$p->render(
				"#set %local% = LOCAL\n#include \"child\"",
				array( 'r' => 'RUNTIME' ),
				null,
				'',
				false
			)
		);

		// The parent's #set never reaches the child, so `%local%` finds no value and stays literal.
		$this->assertSame( 'g=GLOBAL r=RUNTIME local=%local%', $out );
	}

	public function test_a_runtime_value_cannot_carry_a_verbatim_token_through_a_render_context(): void {
		// A ready-made token for `{a}`: U+F0000, the digit pairs of each code point, U+F0001.
		$token   = Parser::encode_verbatim( '{a}' );
		$context = new RenderContext( array(), array(), array( 'v' => "x{$token}y" ) );
		$out     = $this->pipeline( array() )->render( '%v%', array(), $context, '', false );

		// The span range is stripped where runtime values enter, whichever door they use.
		$this->assertSame( 'xy', $out );
		$this->assertSame( 'xy', $this->pipeline( array() )->render( '%v%', array( 'v' => "x{$token}y" ), null, '', false ) );
	}

	public function test_a_large_verbatim_span_decodes_and_leaves_the_others_decodable(): void {
		// The token pattern once repeated a group, and PCRE spent stack per repetition: from about
		// 24,500 characters of content the decode failed and EVERY span stayed encoded, small ones
		// included. 100,000 is past both the JIT stack and the interpreter's recursion limit.
		$big = str_repeat( 'z', 100000 );
		foreach ( array( true, false ) as $post_process ) {
			$out = $this->pipeline( array() )->render( "Small /!{keep}!/ and big /!{$big}!/ end.", array(), null, '', $post_process );
			$this->assertSame( "Small {keep} and big {$big} end.", $out );
		}
		// A token whose digits do not pair up is no token, and stays as it is.
		$odd = "a\u{F0000}\u{F1000}\u{F0001}b";
		$this->assertSame( $odd, Parser::decode_verbatim( $odd ) );
	}

	public function test_validation_after_many_diagnostics_stays_linear(): void {
		$started = microtime( true );
		$result  = ( new \Spintax\Core\Engine\Validator() )->validate( '/#x#/' . str_repeat( '}', 50000 ) );

		$this->assertLessThan( 2.0, microtime( true ) - $started );
		$this->assertCount( 50000, $result['errors'] );
		$this->assertSame( 50005, $result['errors'][49999]['column'] );
	}

	public function test_a_diagnostic_quotes_the_author_text_not_a_verbatim_token(): void {
		$result = ( new \Spintax\Core\Engine\Validator() )->validate( '[<minsize=/!x!/>a|b]' );

		$this->assertNotEmpty( $result['errors'] );
		$this->assertStringContainsString( 'x', $result['errors'][0]['message'] );
		$this->assertStringNotContainsString( "\xF3\xB0", $result['errors'][0]['message'] );
	}

	public function test_a_circular_include_resolves_to_nothing_instead_of_hanging(): void {
		$p = $this->pipeline(
			array(
				'a' => "A\n#include \"b\"",
				'b' => "B\n#include \"a\"",
			)
		);

		$this->assertSame( "A\nB", trim( $p->render( '#include "a"', array(), null, '', false ) ) );
	}

	public function test_a_template_that_includes_itself_resolves_to_nothing(): void {
		$p = $this->pipeline( array( 'a' => "A\n#include \"a\"" ) );

		$this->assertSame( 'A', trim( $p->render( '#include "a"', array(), null, '', false ) ) );
	}

	public function test_the_include_chain_stops_at_the_depth_limit(): void {
		$templates = array();
		for ( $i = 1; $i <= 15; $i++ ) {
			$next            = $i + 1;
			$templates[ "t{$i}" ] = "t{$i}\n#include \"t{$next}\"";
		}

		$p   = $this->pipeline( $templates );
		$out = $p->render( '#include "t1"', array(), null, '', false );

		$this->assertStringContainsString( 't10', $out, 'the chain should run to the depth limit' );
		$this->assertStringNotContainsString( 't11', $out, 'and stop there' );
	}

	public function test_an_exponential_include_tree_is_bounded_by_the_fan_out_budget(): void {
		// Billion laughs: no name ever repeats on a single chain, so the cycle guard never fires —
		// yet each level doubles the work. 2^8 = 256 expansions if nothing bounds it.
		$templates = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$next            = $i + 1;
			$templates[ "n{$i}" ] = "#include \"n{$next}\"\n#include \"n{$next}\"";
		}
		$templates['n8'] = 'x';

		$calls = 0;
		$p     = new Pipeline(
			$this->parser(),
			array(),
			static function ( string $name ) use ( $templates, &$calls ): ?string {
				++$calls;
				return $templates[ $name ] ?? null;
			}
		);

		$out = $p->render( '#include "n0"', array(), null, '', false );

		$this->assertLessThanOrEqual( Pipeline::MAX_INCLUDES, $calls );
		$this->assertNotSame( '', trim( $out ), 'the bounded part still renders' );
	}

	public function test_an_unknown_include_resolves_to_nothing(): void {
		$p = $this->pipeline( array( 'known' => 'here' ) );

		$this->assertSame( '', trim( $p->render( '#include "missing"', array(), null, '', false ) ) );
	}

	public function test_a_host_without_a_source_simply_drops_includes(): void {
		$p = new Pipeline( $this->parser() );

		$this->assertSame( '', trim( $p->render( '#include "anything"', array(), null, '', false ) ) );
	}

	public function test_protected_host_constructs_survive_the_permutation_resolver(): void {
		// Without shielding, `[host id="1"]` is square-bracketed and the permutation resolver eats
		// the brackets. With it, the construct reaches the stage-9 hook intact.
		$p = new Pipeline(
			$this->parser(),
			array(),
			null,
			array( '/\[host\s+[^\]]+\]/i' ),
			static fn( string $text, RenderContext $ctx ): string => str_replace( '[host id="1"]', 'HOSTED', $text )
		);

		$out = $p->render( 'before [host id="1"] after {x|y}', array(), null, '', false );

		$this->assertSame( 'before HOSTED after x', $out );
	}

	public function test_an_unprotected_bracket_construct_is_consumed_by_the_permutation_resolver(): void {
		// The negative half of the case above — it is why `protect` exists at all.
		$p = new Pipeline( $this->parser() );

		$this->assertSame( 'before host after', $p->render( 'before [host] after', array(), null, '', false ) );
	}

	public function test_the_stage_nine_hook_receives_the_child_context(): void {
		$seen = null;
		$p    = new Pipeline(
			$this->parser(),
			array( 'g' => 'G' ),
			null,
			array(),
			static function ( string $text, RenderContext $ctx ) use ( &$seen ): string {
				$seen = $ctx->get_merged_variables();
				return $text;
			}
		);

		$p->render( "#set %loc% = L\nbody", array( 'r' => 'R' ), null, '', false );

		$this->assertSame( array( 'g' => 'G', 'r' => 'R' ), $seen );
	}

	public function test_post_process_runs_once_over_the_assembled_document(): void {
		$p = $this->pipeline( array( 'frag' => 'wait... what?' ) );

		// With the tail on, the fragment is cleaned up as part of the whole document.
		$this->assertSame( 'Wait... What?', $p->render( '#include "frag"' ) );

		// With it off, the fragment comes back untouched — proving the child was NOT post-processed
		// on its own on the way in. One cosmetic pass over the final text, never one per fragment.
		$this->assertSame( 'wait... what?', trim( $p->render( '#include "frag"', array(), null, '', false ) ) );
	}

	public function test_the_locale_is_inherited_by_included_templates(): void {
		$p = $this->pipeline( array( 'count' => '5 {plural 5: файл|файла|файлов}' ) );

		$this->assertSame( '5 файлов', trim( $p->render( '#include "count"', array(), null, 'ru_RU', false ) ) );
	}

	/**
	 * A pipeline whose RNG walks a fixed sequence of offsets.
	 *
	 * The difference between `#set` and `#def` is a difference in how many draws a render
	 * consumes, so a first-option parser cannot tell them apart — both would answer `a`. Walking a
	 * sequence is what makes the distinction observable: two draws produce two values, one draw
	 * produces one that repeats.
	 *
	 * @param list<int> $offsets Offset from the low bound, per successive draw.
	 */
	private function sequenced_pipeline( array $offsets ): Pipeline {
		$index = 0;

		$rng = static function ( int $min, int $max ) use ( $offsets, &$index ): int {
			$offset = $offsets[ $index ] ?? 0;
			++$index;

			return min( $max, $min + $offset );
		};

		return new Pipeline( new Parser( $rng ) );
	}

	public function test_set_is_a_macro_and_re_rolls_at_every_reference(): void {
		$p = $this->sequenced_pipeline( array( 0, 1 ) );

		$this->assertSame(
			'a-b',
			trim( $p->render( "#set %x% = {a|b}\n%x%-%x%", array(), null, '', false ) )
		);
	}

	public function test_def_rolls_once_and_holds_the_value(): void {
		// The same RNG sequence as the test above. `#set` consumes both draws; `#def` consumes the
		// first and never reaches the second.
		$p = $this->sequenced_pipeline( array( 0, 1 ) );

		$this->assertSame(
			'a-a',
			trim( $p->render( "#def %x% = {a|b}\n%x%-%x%", array(), null, '', false ) )
		);
	}

	public function test_def_rolls_permutations_too_so_bracket_type_decides_nothing(): void {
		$p = $this->sequenced_pipeline( array( 1, 0, 1, 0 ) );

		$out = trim( $p->render( "#def %x% = [<sep=-> a|b]\n%x% / %x%", array(), null, '', false ) );
		[ $left, $right ] = explode( ' / ', $out );

		$this->assertSame( $left, $right );
	}

	public function test_def_resolves_against_globals_and_runtime_not_a_bare_context(): void {
		// The roll runs after the context is assembled. Were it to run where the old collapse-once
		// pass sat, `%name%` would freeze as the literal text `%name%`.
		$p = new Pipeline( $this->parser(), array( 'brand' => 'Acme' ) );

		$this->assertSame(
			'Acme/Ltd-a Acme/Ltd-a',
			trim( $p->render( "#def %x% = %brand%/%suffix%-{a|b}\n%x% %x%", array( 'suffix' => 'Ltd' ), null, '', false ) )
		);
	}

	public function test_a_runtime_variable_outranks_a_def_of_the_same_name(): void {
		$p = $this->sequenced_pipeline( array( 0 ) );

		$this->assertSame(
			'RUNTIME',
			trim( $p->render( "#def %x% = {a|b}\n%x%", array( 'x' => 'RUNTIME' ), null, '', false ) )
		);
	}

	public function test_a_def_built_from_another_def_sees_the_frozen_value(): void {
		// Declaration order is deliberately reversed: %b% is defined before the %a% it depends on,
		// so this passes only if the roll resolves in dependency order rather than source order.
		$p = $this->sequenced_pipeline( array( 0 ) );

		$this->assertSame(
			'p! p! p',
			trim( $p->render( "#def %b% = %a%!\n#def %a% = {p|q}\n%b% %b% %a%", array(), null, '', false ) )
		);
	}

	public function test_a_def_counter_agrees_with_the_number_it_prints(): void {
		// The case collapse-once existed to fix, now carried by #def. The failure it guards against
		// is not an unresolved count slot but a disagreement: the printed number and the agreed
		// noun must come from the same draw.
		$p = $this->sequenced_pipeline( array( 1 ) );

		$this->assertSame(
			'Принимаем 4: валюты',
			trim( $p->render( "#def %n% = {1|4|9}\nПринимаем %n%: {plural %n%: валюта|валюты|валют}", array(), null, 'ru_RU', false ) )
		);
	}

	public function test_a_set_counter_drops_the_plural_block_which_is_why_the_linter_exists(): void {
		// Accepted consequence of `#set` being a macro: the count slot still holds `{1|4|9}` when
		// the plural pass runs, so the block resolves to nothing. Pinned here so the behaviour is a
		// decision on record rather than a surprise, and so the validator's `plural.count-macro`
		// diagnostic has something concrete to point authors away from.
		$p = $this->sequenced_pipeline( array( 1 ) );

		$this->assertSame(
			'Принимаем 4:',
			trim( $p->render( "#set %n% = {1|4|9}\nПринимаем %n%: {plural %n%: валюта|валюты|валют}", array(), null, 'ru_RU', false ) )
		);
	}

	public function test_a_def_dependency_hidden_behind_a_set_alias_is_still_ordered(): void {
		// %b% never mentions %a%. It reaches it through the #set alias %s%, which is expanded at
		// reference time, so the dependency is invisible in %b%'s own text. Ordering on direct
		// references alone rolled %b% first and froze an unexpanded %a% into it — which then made
		// the plural block vanish, because its count slot was not a number.
		$p = $this->sequenced_pipeline( array( 0 ) );

		$this->assertSame(
			'1 item',
			trim(
				$p->render(
					"#def %b% = %s% {plural %s%: item|items}\n#set %s% = %a%\n#def %a% = {1|2}\n%b%",
					array(),
					null,
					'en_US',
					false
				)
			)
		);
	}

	public function test_a_def_dependency_hidden_behind_a_global_alias_is_still_ordered(): void {
		// Same shape as the #set-alias case, but the alias lives in the globals layer — which the
		// roll renders against, yet an ordering built only from the local #set map cannot see.
		$p = new Pipeline( $this->parser(), array( 's' => '%a%' ) );

		$this->assertSame(
			'1 item',
			trim(
				$p->render(
					"#def %b% = %s% {plural %s%: item|items}\n#def %a% = {1|2}\n%b%",
					array(),
					null,
					'en_US',
					false
				)
			)
		);
	}

	public function test_a_def_dependency_hidden_behind_a_runtime_alias_is_still_ordered(): void {
		$p = new Pipeline( $this->parser() );

		$this->assertSame(
			'1 item',
			trim(
				$p->render(
					"#def %b% = %s% {plural %s%: item|items}\n#def %a% = {1|2}\n%b%",
					array( 's' => '%a%' ),
					null,
					'en_US',
					false
				)
			)
		);
	}

	/**
	 * @return Pipeline A pipeline that protects `[host …]` and marks whatever survives to stage 9.
	 */
	private function host_pipeline( array $globals = array() ): Pipeline {
		return new Pipeline(
			$this->parser(),
			$globals,
			null,
			array( '/\[host\s+[^\]]+\]/i' ),
			static fn( string $text ): string => (string) preg_replace( '/\[host\s+[^\]]+\]/i', '<INTACT>', $text )
		);
	}

	/**
	 * @dataProvider host_construct_sources
	 */
	public function test_a_host_construct_survives_however_it_reaches_the_document( string $template, array $globals ): void {
		// Stage 8 reads `[host id="1"]` as a single-element permutation and strips the brackets, so
		// anything that arrives after the first shield used to reach the stage 9 hook as inert
		// text. True of #set and globals long before #def existed.
		$this->assertSame(
			'<INTACT>',
			trim( $this->host_pipeline( $globals )->render( $template, array(), null, '', false ) )
		);
	}

	/**
	 * @return array<string, array{0: string, 1: array<string, string>}>
	 */
	public function host_construct_sources(): array {
		return array(
			'written in the body' => array( '[host id="1"]', array() ),
			'through a #def'      => array( "#def %x% = [host id=\"1\"]\n%x%", array() ),
			'through a #set'      => array( "#set %x% = [host id=\"1\"]\n%x%", array() ),
			'through a global'    => array( '%g%', array( 'g' => '[host id="1"]' ) ),
			// Enters during the roll's own variable expansion — a second entrance that shielding
			// only at the start of the roll does not cover.
			'into a #def via #set' => array( "#set %s% = [host id=\"1\"]\n#def %x% = %s%\n%x%", array() ),
		);
	}

	public function test_an_empty_directive_value_is_legal_for_both_directives(): void {
		$p = $this->sequenced_pipeline( array( 0 ) );

		// Delimited with parentheses, not brackets: `[…]` is the permutation syntax and would be
		// consumed by stage 8 rather than framing the value.
		$this->assertSame( 'x=() y=()', trim( $p->render( "#set %x% =\n#def %y% =\nx=(%x%) y=(%y%)", array(), null, '', false ) ) );
	}

	/**
	 * An expansion bomb renders instead of ending the process (spintax-js#69).
	 *
	 * 62 characters. Each pass replaces one reference with two, so 51 passes is 2^51 —
	 * this engine died with `Allowed memory size exhausted`, and so did every other engine
	 * in the family. Acyclic doubling does the same, so the cycle guard never sees it.
	 *
	 * What is asserted is the contract: it terminates, it does not throw, the output is
	 * bounded, and the references it could not afford stay literal. The exact text is
	 * deliberately NOT pinned — the engines expand by different mechanisms and stop in
	 * different places, which is why no corpus fixture covers it.
	 */
	public function test_an_expansion_bomb_renders_instead_of_ending_the_process(): void {
		$out = ( new Pipeline() )->render( "#set %a% = %b% %b%\n#set %b% = %a% %a%\n%a%", array(), null, 'en' );

		$this->assertLessThan( 4 * 1024 * 1024, strlen( $out ) );
		$this->assertStringContainsString( '%b%', $out );
	}

	/**
	 * The bound must be invisible to real work: this is the shape a host actually sends.
	 */
	public function test_an_ordinary_template_is_nowhere_near_the_expansion_budget(): void {
		$p = $this->sequenced_pipeline( array( 0 ) );

		$out = $p->render( "#set %greeting% = {Hi|Hello}\n#def %n% = 2\n%greeting%, {plural %n%: guest|guests}!", array(), null, 'en', false );

		$this->assertSame( 'Hi, guests!', trim( $out ) );
	}

	// ── rolling definitions does not pay for every definition again ──────────────

	/**
	 * Ordering a chain is linear, and this is the tripwire.
	 *
	 * Ordering used to re-test every pending name against a live `in_array()` list, so a chain
	 * whose every definition depends on the one declared AFTER it advanced by one name per sweep
	 * and re-walked the rest each time. The bound is deliberately far above the measured cost —
	 * 0.03 s here, against 10.8 s for the same template before the fix — so it says nothing about
	 * how fast the machine is and everything about which ordering ran.
	 */
	public function test_ordering_a_reverse_chain_of_definitions_does_not_go_quadratic_again(): void {
		$lines = array();
		for ( $i = 0; $i < 3199; $i++ ) {
			$lines[] = "#def %d{$i}% = %d" . ( $i + 1 ) . '%';
		}
		$lines[] = '#def %d3199% = x';
		$lines[] = '%d0%';

		$p        = $this->sequenced_pipeline( array( 0 ) );
		$template = implode( "\n", $lines );

		$started = hrtime( true );
		$out     = $p->render( $template, array(), null, '', false );
		$elapsed = ( hrtime( true ) - $started ) / 1e9;

		$this->assertSame( 'x', trim( $out ) );
		$this->assertLessThan( 3.0, $elapsed, sprintf( 'rolling a 3 200-definition chain took %.3f s', $elapsed ) );
	}

	/**
	 * Rolling independent definitions is linear, and this is the tripwire.
	 *
	 * Each roll used to be handed a freshly merged copy of the map of rolled values, re-derive
	 * whether any of them carried a NUL, and re-lowercase every key — three passes over a map
	 * that grows by one name per definition. 0.05 s here, against 18.2 s before the fix.
	 */
	public function test_rolling_independent_definitions_does_not_go_quadratic_again(): void {
		$lines = array();
		for ( $i = 0; $i < 12800; $i++ ) {
			$lines[] = "#def %d{$i}% = {a|b}";
		}
		$lines[] = '%d0%';

		$p        = $this->sequenced_pipeline( array( 0 ) );
		$template = implode( "\n", $lines );

		$started = hrtime( true );
		$out     = $p->render( $template, array(), null, '', false );
		$elapsed = ( hrtime( true ) - $started ) / 1e9;

		$this->assertSame( 'a', trim( $out ) );
		$this->assertLessThan( 3.0, $elapsed, sprintf( 'rolling 12 800 independent definitions took %.3f s', $elapsed ) );
	}

	/**
	 * A parser subclass keeps intercepting definition rolls, not just the body.
	 *
	 * `Pipeline` takes an injected parser, so overriding `expand_variables()` is a real extension
	 * path — and before `expand_normalised_variables()` existed, the rolls went through the same
	 * public method the body does. The shortcut past the key pass must not become a shortcut past
	 * the subclass: where there is an override, the roll hands the work back to it.
	 */
	public function test_a_parser_subclass_still_intercepts_a_definition_roll(): void {
		$parser = new class( static fn( int $min, int $max ): int => $min ) extends Parser {
			public function expand_variables( string $text, array $variables, ?int &$shared_budget = null ): string {
				return '<>' . parent::expand_variables( $text, $variables, $shared_budget );
			}
		};

		$out = ( new Pipeline( $parser ) )->render( "#def %a% = x\n%a%", array(), null, '', false );

		// Twice: once rolling `%a%`, once expanding the body — one would mean the roll went round.
		$this->assertSame( 2, substr_count( $out, '<>' ) );
	}

	/**
	 * The bound must be invisible to real work, here too.
	 */
	public function test_an_ordinary_template_is_nowhere_near_the_rolling_bound(): void {
		$p = $this->sequenced_pipeline( array( 0 ) );

		$started = hrtime( true );
		$out     = $p->render( "#set %city% = {Rome|Oslo}\n#def %greet% = {Hi|Hello}\n%greet%, %city%!", array(), null, 'en', false );
		$elapsed = ( hrtime( true ) - $started ) / 1e9;

		$this->assertSame( 'Hi, Rome!', trim( $out ) );
		$this->assertLessThan( 0.1, $elapsed, sprintf( 'an ordinary template took %.4f s', $elapsed ) );
	}
}
