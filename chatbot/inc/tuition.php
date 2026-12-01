<?php
/** Read only the tuition schedules already published by the existing CMS. */
declare(strict_types=1);

function gncbot_tuition_path(string $url): ?string {
    if (!preg_match('~^/uploads/tuition-fees/(college|graduate-school|senior-high-school|basic-education)/[^/\\\\\x00-\x1f]+\.pdf$~iD', $url)
        || str_contains($url, '..') || str_contains($url, '%')) return null;
    $root=realpath(__DIR__.'/../../uploads/tuition-fees');
    $file=realpath(__DIR__.'/../..'.$url);
    if(!$root||!$file||!str_starts_with($file,$root.DIRECTORY_SEPARATOR)||!is_file($file)||!is_readable($file)||is_link(__DIR__.'/../..'.$url))return null;
    $stream=fopen($file,'rb');if(!$stream)return null;
    try{$header=fread($stream,5);}finally{fclose($stream);}
    return $header==='%PDF-'?$file:null;
}

function gncbot_tuition_documents(PDO $db, string $question, ?string $program, string $programName, ?string $category): array {
    $categories=['college','graduate-school','senior-high-school','basic-education'];
    try{$rows=$db->query('SELECT document_id,category_key,title,file_path FROM tuition_fee_documents ORDER BY document_id DESC')->fetchAll(PDO::FETCH_ASSOC);}
    catch(PDOException $e){
        if(!in_array($e->getCode(),['42S02','HY000'],true))throw $e;
        // Same legacy folder fallback used by the public tuition page.
        if($e->getCode()==='HY000'&&!str_contains($e->getMessage(),'no such table'))throw $e;
        $rows=[];
        foreach($categories as $key)foreach(glob(__DIR__.'/../../uploads/tuition-fees/'.$key.'/*.pdf')?:[] as $path){
            if(preg_match('/^[a-f0-9]{32}\.pdf$/i',basename($path)))continue; // orphan upload, not a legacy named schedule
            $rows[]=['document_id'=>0,'category_key'=>$key,'title'=>str_replace(['_','-'],' ',pathinfo($path,PATHINFO_FILENAME)),'file_path'=>'/uploads/tuition-fees/'.$key.'/'.basename($path)];
        }
    }
    $q=mb_strtolower($question);$names=preg_split('/[^\pL\pN]+/u',mb_strtolower($programName))?:[];
    $names=array_filter($names,static fn($word)=>mb_strlen($word)>3&&!in_array($word,['bachelor','science','arts','master','doctor','education'],true));
    $out=[];
    foreach($rows as $row){
        if(!in_array($row['category_key'],$categories,true)||($category!==null&&$row['category_key']!==$category))continue;
        $path=gncbot_tuition_path((string)$row['file_path']);if(!$path)continue;
        $title=mb_strtolower((string)$row['title']);$score=0;
        if($category!==null&&$row['category_key']===$category)$score+=5;
        if($program&&preg_match('/\b'.preg_quote(mb_strtolower($program),'/').'\b/u',$title))$score+=30;
        foreach($names as $word)if(str_contains($title,$word))$score+=5;
        foreach(preg_split('/[^\pL\pN]+/u',$q)?:[] as $word)if(mb_strlen($word)>3&&str_contains($title,$word))$score+=2;
        $row['score']=$score;$out[]=$row;
    }
    usort($out,static fn($a,$b)=>$b['score']<=>$a['score'] ?: (int)$b['document_id']<=>(int)$a['document_id']);
    return array_slice($out,0,12);
}

/**
 * Parse /ToUnicode CMap tables (beginbfchar / beginbfrange) used by Word, Google Docs, and Chrome PDFs.
 * @return array<string,string> uppercase hex glyph code => UTF-8 string
 */
function gncbot_pdf_parse_cmap(string $stream): array {
    $map = [];
    if (preg_match_all('/beginbfchar\s*(.*?)\s*endbfchar/s', $stream, $blocks)) {
        foreach ($blocks[1] as $block) {
            if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $pairs, PREG_SET_ORDER)) {
                foreach ($pairs as $p) {
                    $bin = @hex2bin(strlen($p[2]) % 2 === 0 ? $p[2] : '0' . $p[2]);
                    if ($bin !== false) {
                        $utf8 = function_exists('mb_convert_encoding')
                            ? @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE')
                            : $bin;
                        if (is_string($utf8) && $utf8 !== '') {
                            $map[strtoupper($p[1])] = $utf8;
                        }
                    }
                }
            }
        }
    }
    if (preg_match_all('/beginbfrange\s*(.*?)\s*endbfrange/s', $stream, $blocks)) {
        foreach ($blocks[1] as $block) {
            if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $ranges, PREG_SET_ORDER)) {
                foreach ($ranges as $r) {
                    $start = hexdec($r[1]);
                    $end   = hexdec($r[2]);
                    $dest  = hexdec($r[3]);
                    $pad   = strlen($r[1]);
                    if ($end < $start || ($end - $start) > 512) { continue; }
                    for ($c = $start; $c <= $end; $c++) {
                        $codeHex = strtoupper(str_pad(dechex((int)$c), $pad, '0', STR_PAD_LEFT));
                        $uHex = str_pad(dechex((int)($dest + ($c - $start))), 4, '0', STR_PAD_LEFT);
                        if (strlen($uHex) % 2 !== 0) { $uHex = '0' . $uHex; }
                        $bin = @hex2bin($uHex);
                        if ($bin !== false) {
                            $utf8 = function_exists('mb_convert_encoding')
                                ? @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE')
                                : $bin;
                            if (is_string($utf8) && $utf8 !== '') {
                                $map[$codeHex] = $utf8;
                            }
                        }
                    }
                }
            }
        }
    }
    return $map;
}

/** Decode a PDF hex string using the collected CMap (or UTF-16BE/ASCII fallback). */
function gncbot_pdf_decode_hex(string $hex, array $cmap, int $codeLen): string {
    $hex = strtoupper(preg_replace('/\s+/', '', $hex) ?? '');
    if ($hex === '') { return ''; }
    if ($cmap && $codeLen > 0) {
        $out = '';
        $n = strlen($hex);
        for ($i = 0; $i + $codeLen <= $n; $i += $codeLen) {
            $k = substr($hex, $i, $codeLen);
            if (isset($cmap[$k])) {
                $out .= $cmap[$k];
            } elseif ($codeLen === 4) {
                $v = hexdec($k);
                if ($v >= 32 && $v <= 126) { $out .= chr((int)$v); }
            }
        }
        if ($out !== '') { return $out; }
    }
    if (strlen($hex) % 2 !== 0) { $hex .= '0'; }
    $bin = @hex2bin($hex);
    if ($bin === false) { return ''; }
    if (str_starts_with($bin, "\xFE\xFF") && function_exists('mb_convert_encoding')) {
        return (string)@mb_convert_encoding(substr($bin, 2), 'UTF-8', 'UTF-16BE');
    }
    return $bin;
}

/**
 * Lightweight pure-PHP text extractor for digital PDFs (literal text, FlateDecode, and /ToUnicode CMap hex text).
 * No external runtimes or binaries required. Returns empty string for scanned/image-only PDFs.
 */
function gncbot_tuition_extract_text(string $bytes, int $maxChars = 3500): string {
    $decodedStreams = [];
    $cmap = [];
    $codeLen = 4;

    if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $bytes, $streams)) {
        foreach (array_slice($streams[1], 0, 80) as $stream) {
            $decoded = @gzuncompress($stream);
            if ($decoded === false) {
                $decoded = @gzinflate($stream);
            }
            $text = is_string($decoded) ? $decoded : $stream;
            if (str_contains($text, 'beginbfchar') || str_contains($text, 'beginbfrange')) {
                $parsed = gncbot_pdf_parse_cmap($text);
                if ($parsed) {
                    $firstKey = (string)array_key_first($parsed);
                    if (strlen($firstKey) === 2 || strlen($firstKey) === 4) {
                        $codeLen = strlen($firstKey);
                    }
                    $cmap += $parsed;
                }
                continue;
            }
            if (str_contains($text, 'Tj') || str_contains($text, 'TJ')) {
                $decodedStreams[] = $text;
            }
        }
    }

    $lines = [];
    foreach ($decodedStreams as $text) {
        // Split loosely on text-object / newline positioning operators so table rows stay separated.
        $segments = preg_split('/\b(?:ET|T\*)\b|(?:\s-?\d+(?:\.\d+)?\s+-?\d+(?:\.\d+)?\s+T[dD]\b)/', $text) ?: [$text];
        foreach ($segments as $seg) {
            $parts = [];
            if (preg_match_all('/(\((?:[^()\\\\]|\\\\.)*\)|<[0-9A-Fa-f\s]+>)\s*Tj|\[(.*?)\]\s*TJ/s', $seg, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    if ($m[1] !== '') {
                        $tok = $m[1];
                        $parts[] = $tok[0] === '('
                            ? stripcslashes(substr($tok, 1, -1))
                            : gncbot_pdf_decode_hex(substr($tok, 1, -1), $cmap, $codeLen);
                    } elseif (isset($m[2]) && $m[2] !== '') {
                        if (preg_match_all('/\((?:[^()\\\\]|\\\\.)*\)|<[0-9A-Fa-f\s]+>/', $m[2], $items)) {
                            $piece = '';
                            foreach ($items[0] as $it) {
                                $piece .= $it[0] === '('
                                    ? stripcslashes(substr($it, 1, -1))
                                    : gncbot_pdf_decode_hex(substr($it, 1, -1), $cmap, $codeLen);
                            }
                            $parts[] = $piece;
                        }
                    }
                }
            }
            if ($parts) {
                $row = trim(preg_replace('/[ \t]+/u', ' ', implode(' ', $parts)) ?? '');
                if ($row !== '') { $lines[] = $row; }
            }
        }
        if (strlen(implode("\n", $lines)) >= $maxChars * 2) {
            break;
        }
    }

    if (!$lines) {
        return '';
    }
    $joined = implode("\n", $lines);
    $joined = preg_replace('/[^\P{C}\n\t]+/u', ' ', $joined) ?? '';
    $joined = preg_replace('/[<>]+/u', ' ', $joined) ?? $joined;
    $joined = trim(preg_replace("/[ \t]+\n|\n[ \t]+/", "\n", $joined) ?? $joined);
    $joined = preg_replace("/\n{3,}/", "\n\n", $joined) ?? $joined;
    // Require a reasonable ratio of readable alphanumeric characters so binary/cid garbage is discarded.
    $len = function_exists('mb_strlen') ? mb_strlen($joined) : strlen($joined);
    if ($len < 20) {
        return '';
    }
    $alnum = preg_match_all('/[\p{L}\p{N}₱$.,:\-\/\s]/u', $joined);
    if ($alnum === false || ($alnum / max(1, $len)) < 0.70) {
        return '';
    }
    if ($len > $maxChars) {
        $cut = function_exists('mb_substr') ? mb_substr($joined, 0, $maxChars) : substr($joined, 0, $maxChars);
        return rtrim($cut) . '...';
    }
    return $joined;
}

/**
 * Prepare bounded, safe tuition PDF descriptors and optional pure-PHP text excerpts for GroqCloud.
 * No external converter or persistent copy is used.
 * @return array<int,array{title:string,category_key:string,url:string,text:string,fingerprint:string}>
 */
function gncbot_tuition_excerpts(array $documents): array {
    $out = [];
    $total = 0;
    $count = 0;
    $seen = [];
    foreach ($documents as $document) {
        if ($count >= 3) break;
        $path = gncbot_tuition_path((string)($document['file_path'] ?? ''));
        if (!$path || isset($seen[$path])) continue;
        $size = filesize($path);
        if (!$size || $size > 8 * 1024 * 1024 || $total + $size > 8 * 1024 * 1024) continue;
        $bytes = file_get_contents($path, false, null, 0, 8 * 1024 * 1024 + 1);
        if ($bytes === false || strlen($bytes) !== $size || !str_starts_with($bytes, '%PDF-')) continue;
        $total += $size;
        $count++;
        $seen[$path] = true;
        $title = mb_substr(trim(preg_replace('/[\x00-\x1f<>]/u', ' ', (string)$document['title']) ?? ''), 0, 255);
        $out[] = [
            'title'        => $title,
            'category_key' => (string)$document['category_key'],
            'url'          => gncbot_url((string)$document['file_path']),
            'text'         => gncbot_tuition_extract_text($bytes, 3500),
            'fingerprint'  => hash('sha256', $bytes),
        ];
    }
    return $out;
}
