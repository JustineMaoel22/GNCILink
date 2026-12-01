<?php
/** Bounded ISO-BMFF validation, not a decoder or transcoder. Existing URLs are never inspected. */
function videoUploadInvalid(): never {
    throw new InvalidArgumentException('Choose a complete MP4 video exported as H.264 with optional AAC audio. MOV, AVI and new WebM uploads are not supported.');
}

function videoUploadBoxes(string $bytes, int $start = 0, ?int $end = null): array {
    $end ??= strlen($bytes); $boxes = [];
    while ($start < $end) {
        if ($end - $start < 8 || count($boxes) > 20000) videoUploadInvalid();
        $size = unpack('N', substr($bytes, $start, 4))[1];
        if ($size < 8 || $size > $end - $start) videoUploadInvalid();
        $boxes[] = ['type'=>substr($bytes, $start + 4, 4), 'data'=>substr($bytes, $start + 8, $size - 8)];
        $start += $size;
    }
    return $boxes;
}

function videoUploadChild(array $boxes, string $type): string {
    $matches = array_values(array_filter($boxes, static fn($box) => $box['type'] === $type));
    if (count($matches) !== 1) videoUploadInvalid();
    return $matches[0]['data'];
}

function videoUploadValidate(string $path, string $name): array {
    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'mp4') videoUploadInvalid();
    $size = filesize($path);
    if (!$size || $size > mediaUploadLimit('MEDIA_VIDEO_MAX_BYTES', 50 * 1024 * 1024)) throw new InvalidArgumentException('Video exceeds the configured upload size limit.');
    if (class_exists('finfo') && !in_array((new finfo(FILEINFO_MIME_TYPE))->file($path), ['video/mp4', 'application/mp4'], true)) videoUploadInvalid();
    $stream = @fopen($path, 'rb');
    if (!$stream) videoUploadInvalid();
    $moov = null; $mdat = []; $brand = false; $offset = 0; $count = 0;
    try {
        while ($offset < $size) {
            if (++$count > 10000 || $size - $offset < 8) videoUploadInvalid();
            fseek($stream, $offset); $header = fread($stream, 8);
            $length = unpack('N', substr($header, 0, 4))[1]; $type = substr($header, 4, 4); $headerSize = 8;
            if ($length === 1) {
                $large = fread($stream, 8);
                if (strlen($large) !== 8) videoUploadInvalid();
                $parts = unpack('Nhigh/Nlow', $large);
                if ($parts['high'] !== 0) videoUploadInvalid();
                $length = $parts['low']; $headerSize = 16;
            } elseif ($length === 0) $length = $size - $offset;
            if ($length < $headerSize || $length > $size - $offset) videoUploadInvalid();
            if ($type === 'ftyp') {
                if ($brand || $length < 20 || $length > 4096) videoUploadInvalid();
                $data = fread($stream, $length - $headerSize);
                $brands = array_merge([substr($data, 0, 4)], str_split(substr($data, 8), 4));
                if (in_array('qt  ', $brands, true) || !array_intersect($brands, ['isom','iso2','mp41','mp42','avc1','M4V '])) videoUploadInvalid();
                $brand = true;
            } elseif ($type === 'moov') {
                if ($moov !== null || $length > 8 * 1024 * 1024) videoUploadInvalid();
                $moov = fread($stream, $length - $headerSize);
            } elseif ($type === 'mdat') {
                if ($length <= $headerSize) videoUploadInvalid();
                $mdat[] = [$offset + $headerSize, $offset + $length];
            }
            $offset += $length;
        }
    } finally { fclose($stream); }
    if (!$brand || $moov === null || !$mdat) videoUploadInvalid();
    $boxes = videoUploadBoxes($moov);
    $mvhd = videoUploadChild($boxes, 'mvhd');
    if (strlen($mvhd) < 20) videoUploadInvalid();
    $version = ord($mvhd[0]);
    if ($version === 0) { $scale = unpack('N', substr($mvhd, 12, 4))[1]; $duration = unpack('N', substr($mvhd, 16, 4))[1]; }
    elseif ($version === 1 && strlen($mvhd) >= 32) {
        $scale = unpack('N', substr($mvhd, 20, 4))[1]; $parts = unpack('Nhigh/Nlow', substr($mvhd, 24, 8));
        if ($parts['high'] !== 0) videoUploadInvalid(); $duration = $parts['low'];
    } else videoUploadInvalid();
    if ($scale === 0 || $duration === 0) videoUploadInvalid();
    $seconds = $duration / $scale;
    if ($seconds > mediaUploadLimit('MEDIA_VIDEO_MAX_SECONDS', 600)) throw new InvalidArgumentException('Video exceeds the configured duration limit.');
    $video = false; $audio = false;
    foreach ($boxes as $box) {
        if ($box['type'] !== 'trak') continue;
        $mdia = videoUploadBoxes(videoUploadChild(videoUploadBoxes($box['data']), 'mdia'));
        $handler = videoUploadChild($mdia, 'hdlr');
        $kind = substr($handler, 8, 4);
        if (!in_array($kind, ['vide', 'soun'], true)) videoUploadInvalid();
        $stbl = videoUploadBoxes(videoUploadChild(videoUploadBoxes(videoUploadChild($mdia, 'minf')), 'stbl'));
        $stsd = videoUploadChild($stbl, 'stsd');
        if (strlen($stsd) < 16 || unpack('N', substr($stsd, 4, 4))[1] !== 1) videoUploadInvalid();
        $entries = videoUploadBoxes($stsd, 8);
        if (count($entries) !== 1) videoUploadInvalid();
        $entry = $entries[0];
        if ($kind === 'vide') {
            if (!in_array($entry['type'], ['avc1', 'avc3'], true) || strlen($entry['data']) < 78) videoUploadInvalid();
            $config = videoUploadChild(videoUploadBoxes($entry['data'], 78), 'avcC');
            if (strlen($config) < 7 || ord($config[0]) !== 1) videoUploadInvalid();
            $video = true;
        } else {
            if ($entry['type'] !== 'mp4a' || strlen($entry['data']) < 28) videoUploadInvalid();
            $config = videoUploadChild(videoUploadBoxes($entry['data'], 28), 'esds');
            // MPEG-4 Audio object type inside a DecoderConfigDescriptor (bounded descriptor length).
            if (!preg_match('/\x04(?:[\x80-\xff]{0,3})[\x00-\x7f]\x40/s', $config)) videoUploadInvalid();
            $audio = true;
        }
        $stsz = videoUploadChild($stbl, 'stsz');
        if (strlen($stsz) < 12) videoUploadInvalid();
        $sampleSize = unpack('N', substr($stsz, 4, 4))[1]; $samples = unpack('N', substr($stsz, 8, 4))[1];
        if (!$samples || $samples > 2000000 || (!$sampleSize && strlen($stsz) !== 12 + $samples * 4)) videoUploadInvalid();
        $sampleBytes = $sampleSize ? $sampleSize * $samples : array_sum(unpack('N*', substr($stsz, 12)));
        if ($sampleBytes <= 0 || $sampleBytes > array_sum(array_map(static fn($range) => $range[1] - $range[0], $mdat))) videoUploadInvalid();
        $offsetBoxes = array_values(array_filter($stbl, static fn($b) => in_array($b['type'], ['stco','co64'], true)));
        if (count($offsetBoxes) !== 1) videoUploadInvalid();
        $chunks = $offsetBoxes[0]['data']; $width = $offsetBoxes[0]['type'] === 'stco' ? 4 : 8;
        if (strlen($chunks) < 8) videoUploadInvalid();
        $chunkCount = unpack('N', substr($chunks, 4, 4))[1];
        if (!$chunkCount || strlen($chunks) !== 8 + $chunkCount * $width) videoUploadInvalid();
        for ($i = 0; $i < $chunkCount; $i++) {
            $raw = substr($chunks, 8 + $i * $width, $width);
            if ($width === 8 && substr($raw, 0, 4) !== "\0\0\0\0") videoUploadInvalid();
            $position = unpack('N', substr($raw, -4))[1]; $inside = false;
            foreach ($mdat as [$begin, $end]) if ($position >= $begin && $position < $end) $inside = true;
            if (!$inside) videoUploadInvalid();
        }
    }
    if (!$video) videoUploadInvalid();
    return ['mime'=>'video/mp4', 'extension'=>'mp4', 'duration'=>$seconds, 'audio'=>$audio];
}
