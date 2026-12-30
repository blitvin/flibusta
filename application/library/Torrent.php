<?php
/** Calls tools/torrent.py, which does everything that involves BitTorrent. */
class Torrent
{
	/**
	 * Runs a command and returns its standard output. Lines on standard error are
	 * progress messages, unless the command fails - then the last one is the reason.
	 * @param list<string> $args
	 * @param ?callable(string):void $log
	 */
	public static function run(array $args, ?callable $log = null): string
	{
		// A file, not a pipe: a long file list would fill the pipe while we read the messages.
		$stdout = tmpfile();
		$proc = proc_open(['python3', '/tools/torrent.py', ...$args], [['file', '/dev/null', 'r'], $stdout, ['pipe', 'w']], $pipes);
		if ($proc === false) {
			throw new RuntimeException('Не удалось запустить torrent.py');
		}
		$last = '';
		while (($line = fgets($pipes[2])) !== false) {
			$line = rtrim($line);
			if ($last !== '' && $log !== null) {
				$log($last);
			}
			$last = $line;
		}
		if (proc_close($proc) !== 0) {
			throw new RuntimeException($last !== '' ? $last : 'torrent.py завершился с ошибкой');
		}
		if ($last !== '' && $log !== null) {
			$log($last);
		}
		rewind($stdout);
		return (string)stream_get_contents($stdout);
	}

	/** @return array{infohash:string, name:string, files:list<array{index:int, path:string, size:int, file_hash:?string, piece_hash:?string}>} */
	public static function info(string $torrentFile): array
	{
		return json_decode(self::run(['info', $torrentFile]), true, 512, JSON_THROW_ON_ERROR);
	}
}
