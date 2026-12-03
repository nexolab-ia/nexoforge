<?php

namespace NexoForge\Access;

/**
 * What the AI user may do with content: the 3-level setting that replaces the drafts-only switch.
 *
 *  - direct    the AI applies its changes (the default, as before).
 *  - drafts    the AI cannot publish and cannot touch published content (the old "require draft").
 *  - proposals nothing the AI prepares is written: it is stored as a proposal for a person to review.
 *              WordPress capabilities are as strict as in `drafts`, because writes go through proposals.
 *
 * Stored in one option. Until it exists the old option (AiUser::DRAFT_OPTION) decides, and migrate()
 * copies that decision into the new option without removing the old one. A stored value that is not
 * one of the three levels fails closed to `proposals`, the most restrictive: the AI can still read and
 * prepare work, but nothing reaches the site without a person. (An unreadable old option keeps its old
 * meaning: anything but '0' is drafts.)
 */
final class WriteMode {

	public const OPTION    = 'nexoforge_ai_write_mode';
	public const DIRECT    = 'direct';
	public const DRAFTS    = 'drafts';
	public const PROPOSALS = 'proposals';

	/** @return list<string> Least to most restrictive. */
	public static function values(): array {
		return array( self::DIRECT, self::DRAFTS, self::PROPOSALS );
	}

	public function current(): string {
		$stored = get_option( self::OPTION, null );
		if ( null === $stored ) {
			return $this->from_legacy();
		}
		return is_string( $stored ) && in_array( $stored, self::values(), true ) ? $stored : self::PROPOSALS;
	}

	/**
	 * Persists the level derived from the old option when the new one does not exist yet. Idempotent;
	 * never overwrites a stored level and never deletes the old option.
	 */
	public function migrate(): void {
		if ( null === get_option( self::OPTION, null ) ) {
			add_option( self::OPTION, $this->from_legacy() );
		}
	}

	/**
	 * @return bool False (nothing stored) when the level is not one of values().
	 */
	public function set( string $mode ): bool {
		if ( ! in_array( $mode, self::values(), true ) ) {
			return false;
		}
		update_option( self::OPTION, $mode );
		return true;
	}

	/** Whether the AI user lacks publishing and published-content capabilities (drafts and proposals). */
	public function restricts_publishing(): bool {
		return self::DIRECT !== $this->current();
	}

	/** Whether the current user is the AI user and its writes must become proposals. */
	public function proposals_active(): bool {
		$ai = new AiUser();
		return $ai->is_ai_user( get_current_user_id() ) && self::PROPOSALS === $this->current();
	}

	private function from_legacy(): string {
		return '0' !== (string) get_option( AiUser::DRAFT_OPTION, '0' ) ? self::DRAFTS : self::DIRECT;
	}
}
