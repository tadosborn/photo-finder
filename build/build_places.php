<?php
// Builds lib/places.tsv.gz, the place list Photo Finder names locations from (lib/Places.php),
// from three GeoNames files (https://download.geonames.org/export/dump/, CC BY 4.0):
//   cities1000.zip (or .txt)  every populated place of 1,000+ people
//   admin1CodesASCII.txt      state / province names
//   countryInfo.txt           country names and ISO codes
//    php build/build_places.php <folder with the three files> [lib/places.tsv.gz]
//
// Output, gzip'd tab-separated lines:
//   V <date of the GeoNames files>
//   C <ISO2> <ISO3> <country name>
//   P <lat> <lon> <place name> <state name> <ISO2> <population>
// Neighbourhoods and historical, abandoned or destroyed places are left out (PPLX, PPLH, PPLQ,
// PPLW, PPLCH): the name written is the town a photo was taken in.
declare(strict_types=1);
[$dir, $out] = [$argv[1] ?? '', $argv[2] ?? __DIR__ . '/../lib/places.tsv.gz'];
if (!is_dir($dir)) { fwrite(STDERR, "usage: php build_places.php <geonames folder> [out]\n"); exit(2); }

$countries = [];
foreach (file("$dir/countryInfo.txt", FILE_IGNORE_NEW_LINES) as $l) {
    if ($l === '' || $l[0] === '#') continue;
    $c = explode("\t", $l);
    if (count($c) > 4 && strlen($c[0]) === 2) $countries[$c[0]] = [$c[1], $c[4]];
}
$admin1 = [];
foreach (file("$dir/admin1CodesASCII.txt", FILE_IGNORE_NEW_LINES) as $l) {
    $c = explode("\t", $l);
    if (count($c) > 1) $admin1[$c[0]] = $c[1];
}
$src = is_file("$dir/cities1000.txt") ? "$dir/cities1000.txt" : 'zip://' . str_replace('\\', '/', realpath("$dir/cities1000.zip")) . '#cities1000.txt';
$in = fopen($src, 'r');
if (!$in) { fwrite(STDERR, "cannot read $src\n"); exit(1); }
$skip = ['PPLX' => 1, 'PPLH' => 1, 'PPLQ' => 1, 'PPLW' => 1, 'PPLCH' => 1];
$clean = fn(string $s) => trim(preg_replace('/[\t\r\n]+/', ' ', $s) ?? $s);
$gz = gzopen($out . '.tmp', 'wb9');
$date = date('Y-m-d', filemtime("$dir/admin1CodesASCII.txt"));
gzwrite($gz, "V\t$date\n");
ksort($countries);
foreach ($countries as $cc => [$iso3, $name]) gzwrite($gz, "C\t$cc\t$iso3\t" . $clean($name) . "\n");
$n = 0; $kept = 0;
while (($l = fgets($in)) !== false) {
    $c = explode("\t", rtrim($l, "\r\n"));
    if (count($c) < 15) continue;
    $n++;
    if (isset($skip[$c[7]]) || $c[6] !== 'P') continue;
    $cc = $c[8];
    if (!isset($countries[$cc])) continue;
    $state = $admin1[$cc . '.' . $c[10]] ?? '';
    gzwrite($gz, sprintf("P\t%.4f\t%.4f\t%s\t%s\t%s\t%d\n", (float)$c[4], (float)$c[5], $clean($c[1]), $clean($state), $cc, (int)$c[14]));
    $kept++;
}
fclose($in);
gzclose($gz);
rename($out . '.tmp', $out);
printf("%d places read, %d kept, %d countries -> %s (%.1f MB)\n", $n, $kept, count($countries), $out, filesize($out) / 1048576);
