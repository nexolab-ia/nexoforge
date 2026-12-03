<?php

namespace NexoForge\Skill;

/**
 * The built-in NexoForge Divi 5 skill: markdown topics shipped in plugin/skill/*.md.
 *
 * A topic is a file name without ".md". Callers only ever pass a topic name that is matched
 * against the files found on disk, never a path.
 */
final class Library {

	private string $dir;

	public function __construct( ?string $dir = null ) {
		$this->dir = $dir ?? dirname( __DIR__, 2 ) . '/skill';
	}

	/**
	 * @return list<array{topic:string,title:string,summary:string}> Sorted by topic; README first.
	 */
	public function topics(): array {
		$topics = array();
		foreach ( (array) glob( $this->dir . '/*.md' ) as $file ) {
			$topic    = basename( $file, '.md' );
			$markdown = (string) file_get_contents( $file );

			$title = $topic;
			if ( preg_match( '/^#\s+(.+)$/m', $markdown, $m ) ) {
				$title = trim( $m[1] );
			}
			// The summary is the first "> " quote line of the file.
			$summary = '';
			if ( preg_match( '/^>\s+(.+)$/m', $markdown, $m ) ) {
				$summary = trim( $m[1] );
			}
			$topics[] = array(
				'topic'   => $topic,
				'title'   => $title,
				'summary' => $summary,
			);
		}
		usort(
			$topics,
			static fn( array $a, array $b ) => array( 'README' === $a['topic'] ? 0 : 1, $a['topic'] ) <=> array( 'README' === $b['topic'] ? 0 : 1, $b['topic'] )
		);
		return $topics;
	}

	/**
	 * @return list<string>
	 */
	public function names(): array {
		return array_column( $this->topics(), 'topic' );
	}

	/**
	 * Markdown of one topic, or null when there is no such topic (exact, case-sensitive match).
	 */
	public function read( string $topic ): ?string {
		if ( ! in_array( $topic, $this->names(), true ) ) {
			return null;
		}
		$markdown = file_get_contents( $this->dir . '/' . $topic . '.md' );
		return false === $markdown ? null : $markdown;
	}
}
