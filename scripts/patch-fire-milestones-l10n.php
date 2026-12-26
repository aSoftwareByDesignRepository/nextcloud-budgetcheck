<?php

declare(strict_types=1);

/**
 * Adds the FIRE-milestones msgids (fire-milestones-2026-12-26) to
 * l10n/en.json and l10n/de.json, then applies real translations for the
 * remaining shipped locales. Run sync-l10n-keys-from-en.php first is not
 * needed — this script writes every locale directly.
 *
 * Value convention for PHP-rendered strings: literal % is written %% in the
 * stored translation so the vsprintf collapse emits a single %.
 * Named placeholders keep msgid order (the placeholder check compares
 * position). de stays Sie-form; no du-forms anywhere.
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

/** msgid => [en value, de value] — en is identical to the msgid here. */
$new = [
	'Milestones' => ['Milestones', 'Meilensteine'],
	'A quarter of the way' => ['A quarter of the way', 'Ein Viertel des Wegs'],
	'Halfway there' => ['Halfway there', 'Halb geschafft'],
	'Three quarters of the way' => ['Three quarters of the way', 'Drei Viertel des Wegs'],
	'Milestone' => ['Milestone', 'Meilenstein'],
	'passed' => ['passed', 'erreicht'],
	'around {date}' => ['around {date}', 'ungefähr {date}'],
	'not reached at this pace' => ['not reached at this pace', 'bei diesem Tempo nicht erreicht'],
	'Next milestone: {milestone} — around {date}.' => [
		'Next milestone: {milestone} — around {date}.',
		'Nächster Meilenstein: {milestone} — ungefähr {date}.',
	],
	'Next milestone: {milestone} — not reached at this pace.' => [
		'Next milestone: {milestone} — not reached at this pace.',
		'Nächster Meilenstein: {milestone} — bei diesem Tempo nicht erreicht.',
	],
	'today' => ['today', 'heute'],
	'Dots mark amounts you recorded yourself.' => [
		'Dots mark amounts you recorded yourself.',
		'Punkte markieren Beträge, die Sie selbst erfasst haben.',
	],
];

$en = json_decode((string) file_get_contents($base . '/en.json'), true, 512, JSON_THROW_ON_ERROR);
$de = json_decode((string) file_get_contents($base . '/de.json'), true, 512, JSON_THROW_ON_ERROR);
$added = 0;
foreach ($new as $msgid => [$enValue, $deValue]) {
	if (!array_key_exists($msgid, $en['translations'])) {
		$en['translations'][$msgid] = $enValue;
		$added++;
	}
	if (!array_key_exists($msgid, $de['translations'])) {
		$de['translations'][$msgid] = $deValue;
	}
}
file_put_contents($base . '/en.json', $encode($en));
file_put_contents($base . '/de.json', $encode($de));
fwrite(STDOUT, "added {$added} new msgids to en.json + de.json\n");

/*
 * Real translations for the remaining shipped locales. The clause-residuals
 * gate treats English-fallback "you/your" strings in da/nb/sv as corrupted
 * cells, and the project ships real translations for every locale anyway.
 */
$localeStrings = [
	'fr' => [
		'Milestones' => 'Jalons',
		'A quarter of the way' => 'Un quart du chemin',
		'Halfway there' => 'À mi-chemin',
		'Three quarters of the way' => 'Trois quarts du chemin',
		'Milestone' => 'Jalon',
		'passed' => 'atteint',
		'around {date}' => 'vers {date}',
		'not reached at this pace' => 'hors de portée à ce rythme',
		'Next milestone: {milestone} — around {date}.' => 'Prochain jalon : {milestone} — vers {date}.',
		'Next milestone: {milestone} — not reached at this pace.' => 'Prochain jalon : {milestone} — hors de portée à ce rythme.',
		'today' => 'aujourd’hui',
		'Dots mark amounts you recorded yourself.' => 'Les points indiquent les montants que vous avez enregistrés vous-même.',
	],
	'es' => [
		'Milestones' => 'Hitos',
		'A quarter of the way' => 'Un cuarto del camino',
		'Halfway there' => 'A mitad de camino',
		'Three quarters of the way' => 'Tres cuartos del camino',
		'Milestone' => 'Hito',
		'passed' => 'alcanzado',
		'around {date}' => 'hacia {date}',
		'not reached at this pace' => 'fuera de alcance a este ritmo',
		'Next milestone: {milestone} — around {date}.' => 'Próximo hito: {milestone} — hacia {date}.',
		'Next milestone: {milestone} — not reached at this pace.' => 'Próximo hito: {milestone} — fuera de alcance a este ritmo.',
		'today' => 'hoy',
		'Dots mark amounts you recorded yourself.' => 'Los puntos marcan cantidades que usted mismo registró.',
	],
	'da' => [
		'Milestones' => 'Milepæle',
		'A quarter of the way' => 'En fjerdedel af vejen',
		'Halfway there' => 'Halvvejs',
		'Three quarters of the way' => 'Tre fjerdedele af vejen',
		'Milestone' => 'Milepæl',
		'passed' => 'nået',
		'around {date}' => 'omkring {date}',
		'not reached at this pace' => 'ikke nået i dette tempo',
		'Next milestone: {milestone} — around {date}.' => 'Næste milepæl: {milestone} — omkring {date}.',
		'Next milestone: {milestone} — not reached at this pace.' => 'Næste milepæl: {milestone} — ikke nået i dette tempo.',
		'today' => 'i dag',
		'Dots mark amounts you recorded yourself.' => 'Prikkerne markerer beløb, du selv har registreret.',
	],
	'nl' => [
		'Milestones' => 'Mijlpalen',
		'A quarter of the way' => 'Een kwart van de weg',
		'Halfway there' => 'Halverwege',
		'Three quarters of the way' => 'Driekwart van de weg',
		'Milestone' => 'Mijlpaal',
		'passed' => 'gehaald',
		'around {date}' => 'rond {date}',
		'not reached at this pace' => 'in dit tempo niet bereikt',
		'Next milestone: {milestone} — around {date}.' => 'Volgende mijlpaal: {milestone} — rond {date}.',
		'Next milestone: {milestone} — not reached at this pace.' => 'Volgende mijlpaal: {milestone} — in dit tempo niet bereikt.',
		'today' => 'vandaag',
		'Dots mark amounts you recorded yourself.' => 'De puntjes markeren bedragen die u zelf hebt vastgelegd.',
	],
	'it' => [
		'Milestones' => 'Tappe',
		'A quarter of the way' => 'Un quarto della strada',
		'Halfway there' => 'A metà strada',
		'Three quarters of the way' => 'Tre quarti della strada',
		'Milestone' => 'Tappa',
		'passed' => 'superata',
		'around {date}' => 'verso {date}',
		'not reached at this pace' => 'non raggiunta a questo ritmo',
		'Next milestone: {milestone} — around {date}.' => 'Prossima tappa: {milestone} — verso {date}.',
		'Next milestone: {milestone} — not reached at this pace.' => 'Prossima tappa: {milestone} — non raggiunta a questo ritmo.',
		'today' => 'oggi',
		'Dots mark amounts you recorded yourself.' => 'I punti indicano gli importi che hai registrato tu.',
	],
	'pl' => [
		'Milestones' => 'Kamienie milowe',
		'A quarter of the way' => 'Ćwierć drogi',
		'Halfway there' => 'W połowie drogi',
		'Three quarters of the way' => 'Trzy czwarte drogi',
		'Milestone' => 'Kamień milowy',
		'passed' => 'osiągnięty',
		'around {date}' => 'około {date}',
		'not reached at this pace' => 'nieosiągalny w tym tempie',
		'Next milestone: {milestone} — around {date}.' => 'Następny kamień milowy: {milestone} — około {date}.',
		'Next milestone: {milestone} — not reached at this pace.' => 'Następny kamień milowy: {milestone} — nieosiągalny w tym tempie.',
		'today' => 'dziś',
		'Dots mark amounts you recorded yourself.' => 'Kropki oznaczają kwoty zapisane przez ciebie.',
	],
	'sv' => [
		'Milestones' => 'Milstolpar',
		'A quarter of the way' => 'En fjärdedel av vägen',
		'Halfway there' => 'Halvvägs',
		'Three quarters of the way' => 'Tre fjärdedelar av vägen',
		'Milestone' => 'Milstolpe',
		'passed' => 'nådd',
		'around {date}' => 'omkring {date}',
		'not reached at this pace' => 'inte nådd i det här tempot',
		'Next milestone: {milestone} — around {date}.' => 'Nästa milstolpe: {milestone} — omkring {date}.',
		'Next milestone: {milestone} — not reached at this pace.' => 'Nästa milstolpe: {milestone} — inte nådd i det här tempot.',
		'today' => 'i dag',
		'Dots mark amounts you recorded yourself.' => 'Prickarna markerar belopp som du själv har registrerat.',
	],
	'nb' => [
		'Milestones' => 'Milepæler',
		'A quarter of the way' => 'En fjerdedel av veien',
		'Halfway there' => 'Halvveis',
		'Three quarters of the way' => 'Tre fjerdedeler av veien',
		'Milestone' => 'Milepæl',
		'passed' => 'nådd',
		'around {date}' => 'rundt {date}',
		'not reached at this pace' => 'ikke nådd i dette tempoet',
		'Next milestone: {milestone} — around {date}.' => 'Neste milepæl: {milestone} — rundt {date}.',
		'Next milestone: {milestone} — not reached at this pace.' => 'Neste milepæl: {milestone} — ikke nådd i dette tempoet.',
		'today' => 'i dag',
		'Dots mark amounts you recorded yourself.' => 'Prikkene markerer beløp du selv har registrert.',
	],
	'pt' => [
		'Milestones' => 'Marcos',
		'A quarter of the way' => 'Um quarto do caminho',
		'Halfway there' => 'A meio do caminho',
		'Three quarters of the way' => 'Três quartos do caminho',
		'Milestone' => 'Marco',
		'passed' => 'alcançado',
		'around {date}' => 'por volta de {date}',
		'not reached at this pace' => 'não alcançado a este ritmo',
		'Next milestone: {milestone} — around {date}.' => 'Próximo marco: {milestone} — por volta de {date}.',
		'Next milestone: {milestone} — not reached at this pace.' => 'Próximo marco: {milestone} — não alcançado a este ritmo.',
		'today' => 'hoje',
		'Dots mark amounts you recorded yourself.' => 'Os pontos marcam valores que registou.',
	],
	'pt_BR' => [
		'Milestones' => 'Marcos',
		'A quarter of the way' => 'Um quarto do caminho',
		'Halfway there' => 'Na metade do caminho',
		'Three quarters of the way' => 'Três quartos do caminho',
		'Milestone' => 'Marco',
		'passed' => 'alcançado',
		'around {date}' => 'por volta de {date}',
		'not reached at this pace' => 'não alcançado neste ritmo',
		'Next milestone: {milestone} — around {date}.' => 'Próximo marco: {milestone} — por volta de {date}.',
		'Next milestone: {milestone} — not reached at this pace.' => 'Próximo marco: {milestone} — não alcançado neste ritmo.',
		'today' => 'hoje',
		'Dots mark amounts you recorded yourself.' => 'Os pontos marcam valores que você mesmo registrou.',
	],
	'ru' => [
		'Milestones' => 'Ориентиры',
		'A quarter of the way' => 'Четверть пути',
		'Halfway there' => 'Половина пути',
		'Three quarters of the way' => 'Три четверти пути',
		'Milestone' => 'Ориентир',
		'passed' => 'пройден',
		'around {date}' => 'примерно {date}',
		'not reached at this pace' => 'не достигнут в таком темпе',
		'Next milestone: {milestone} — around {date}.' => 'Следующий ориентир: {milestone} — примерно {date}.',
		'Next milestone: {milestone} — not reached at this pace.' => 'Следующий ориентир: {milestone} — не достигнут в таком темпе.',
		'today' => 'сегодня',
		'Dots mark amounts you recorded yourself.' => 'Точки отмечают суммы, которые вы записали сами.',
	],
	'zh_CN' => [
		'Milestones' => '里程碑',
		'A quarter of the way' => '四分之一路程',
		'Halfway there' => '走了一半',
		'Three quarters of the way' => '四分之三路程',
		'Milestone' => '里程碑',
		'passed' => '已达成',
		'around {date}' => '约 {date}',
		'not reached at this pace' => '按此速度无法达成',
		'Next milestone: {milestone} — around {date}.' => '下一个里程碑:{milestone} — 约 {date}。',
		'Next milestone: {milestone} — not reached at this pace.' => '下一个里程碑:{milestone} — 按此速度无法达成。',
		'today' => '今天',
		'Dots mark amounts you recorded yourself.' => '圆点标记您自己记录的金额。',
	],
	'zh_TW' => [
		'Milestones' => '里程碑',
		'A quarter of the way' => '四分之一路程',
		'Halfway there' => '走了一半',
		'Three quarters of the way' => '四分之三路程',
		'Milestone' => '里程碑',
		'passed' => '已達成',
		'around {date}' => '約 {date}',
		'not reached at this pace' => '以此速度無法達成',
		'Next milestone: {milestone} — around {date}.' => '下一個里程碑:{milestone} — 約 {date}。',
		'Next milestone: {milestone} — not reached at this pace.' => '下一個里程碑:{milestone} — 以此速度無法達成。',
		'today' => '今天',
		'Dots mark amounts you recorded yourself.' => '圓點標示您自己記錄的金額。',
	],
	'tr' => [
		'Milestones' => 'Kilometre taşları',
		'A quarter of the way' => 'Yolun dörtte biri',
		'Halfway there' => 'Yarı yolda',
		'Three quarters of the way' => 'Yolun dörtte üçü',
		'Milestone' => 'Kilometre taşı',
		'passed' => 'geçildi',
		'around {date}' => 'yaklaşık {date}',
		'not reached at this pace' => 'bu hızla ulaşılmıyor',
		'Next milestone: {milestone} — around {date}.' => 'Sıradaki kilometre taşı: {milestone} — yaklaşık {date}.',
		'Next milestone: {milestone} — not reached at this pace.' => 'Sıradaki kilometre taşı: {milestone} — bu hızla ulaşılmıyor.',
		'today' => 'bugün',
		'Dots mark amounts you recorded yourself.' => 'Noktalar, kendiniz kaydettiğiniz tutarları gösterir.',
	],
];

foreach ($localeStrings as $locale => $strings) {
	$path = $base . '/' . $locale . '.json';
	$catalog = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
	foreach ($strings as $msgid => $msgstr) {
		$catalog['translations'][$msgid] = $msgstr;
	}
	file_put_contents($path, $encode($catalog));
	fwrite(STDOUT, "{$locale}: applied " . count($strings) . " translations\n");
}
