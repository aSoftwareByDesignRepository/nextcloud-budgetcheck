<?php

declare(strict_types=1);

/**
 * FIRE UX pass (Bachus): the 'next' milestone chip no longer prints its own
 * ETA (the sentence above it already does), orphaning 'around {date}' and
 * 'not reached at this pace' — removed from every catalog. Adds
 * 'Remove line {name}' so remove-buttons announce which line they delete.
 * Run scripts/sync-l10n-variants.php + regenerate-l10n-js.php afterwards.
 */

$base = dirname(__DIR__) . '/l10n';
$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

$encode = static function (array $data) use ($flags): string {
	$translations = $data['translations'] ?? [];
	$pluralForm = $data['pluralForm'] ?? null;
	$lines = ["{\n", "\t\"translations\": {\n"];
	$keys = array_keys($translations);
	$last = count($keys) - 1;
	foreach ($keys as $i => $key) {
		$k = json_encode($key, $flags);
		$v = json_encode($translations[$key], $flags);
		$comma = $i === $last ? '' : ',';
		$lines[] = "\t\t{$k}: {$v}{$comma}\n";
	}
	$lines[] = "\t}";
	$lines[] = is_string($pluralForm) && $pluralForm !== ''
		? ",\n\t\"pluralForm\": " . json_encode($pluralForm, $flags) . "\n"
		: "\n";
	$lines[] = "}\n";
	return implode('', $lines);
};

$remove = ['around {date}', 'not reached at this pace'];
$add = [
	'en' => 'Remove line {name}',
	'de' => 'Zeile {name} entfernen',
	'fr' => 'Supprimer la ligne {name}',
	'es' => 'Eliminar línea {name}',
	'da' => 'Fjern linjen {name}',
	'nl' => 'Regel {name} verwijderen',
	'it' => 'Rimuovi la riga {name}',
	'pl' => 'Usuń wiersz {name}',
	'sv' => 'Ta bort raden {name}',
	'nb' => 'Fjern linjen {name}',
	'pt' => 'Remover a linha {name}',
	'pt_BR' => 'Remover a linha {name}',
	'ru' => 'Удалить строку {name}',
	'zh_CN' => '删除行 {name}',
	'zh_TW' => '刪除行 {name}',
	'tr' => '{name} satırını kaldır',
];

foreach (glob($base . '/*.json') ?: [] as $file) {
	$data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
	if (!is_array($data) || !isset($data['translations']) || !is_array($data['translations'])) {
		continue;
	}
	$locale = basename($file, '.json');
	$changed = false;
	foreach ($remove as $msgid) {
		if (array_key_exists($msgid, $data['translations'])) {
			unset($data['translations'][$msgid]);
			$changed = true;
		}
	}
	if (isset($add[$locale]) && !array_key_exists('Remove line {name}', $data['translations'])) {
		$data['translations']['Remove line {name}'] = $add[$locale];
		$changed = true;
	}
	if ($changed) {
		file_put_contents($file, $encode($data));
		fwrite(STDOUT, "patched {$locale}\n");
	}
}
fwrite(STDOUT, "done\n");
