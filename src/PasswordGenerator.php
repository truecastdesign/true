<?php

namespace True;

/**
 * Generate Word Based Passwords
 * 
 * @version 1.0.1
 * 
*/
class PasswordGenerator
{
	public function generate($words = 4)
	{
		$adjectives = array_values(array_filter(explode(" ", trim((string) file_get_contents(BP.'/vendor/truecastdesign/true/assets/adjectives.txt')))));
		$nouns = array_values(array_filter(explode(" ", trim((string) file_get_contents(BP.'/vendor/truecastdesign/true/assets/nouns.txt')))));

		$pick = static function (array $list): string {
			return $list[random_int(0, count($list) - 1)];
		};

		if ($words == 2)
			$password = $pick($adjectives).' '.$pick($nouns);
		elseif ($words == 3)
			$password = $pick($adjectives).' '.$pick($adjectives).' '.$pick($nouns);
		elseif ($words == 4)
			$password = $pick($adjectives).' '.$pick($nouns).' '.$pick($adjectives).' '.$pick($nouns);
		elseif ($words == 5)
			$password = $pick($adjectives).' '.$pick($adjectives).' '.$pick($nouns).' '.$pick($adjectives).' '.$pick($nouns);
		else {
			$parts = [];
			for ($i = 0; $i < max(1, (int) $words); $i++) {
				$parts[] = ($i % 2 === 0) ? $pick($adjectives) : $pick($nouns);
			}
			$password = implode(' ', $parts);
		}
		return $password;
	}
}
