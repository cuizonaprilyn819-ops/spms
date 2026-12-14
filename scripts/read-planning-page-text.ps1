param([Parameter(Mandatory)][string]$Directory)

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Runtime.WindowsRuntime
$null = [Windows.Storage.StorageFile, Windows.Storage, ContentType=WindowsRuntime]
$null = [Windows.Graphics.Imaging.BitmapDecoder, Windows.Graphics.Imaging, ContentType=WindowsRuntime]
$null = [Windows.Media.Ocr.OcrEngine, Windows.Media.Ocr, ContentType=WindowsRuntime]
$asTask = [System.WindowsRuntimeSystemExtensions].GetMethods() | Where-Object {
    $_.Name -eq 'AsTask' -and $_.IsGenericMethod -and $_.GetParameters().Count -eq 1 -and
    $_.GetParameters()[0].ParameterType.Name -eq 'IAsyncOperation`1'
} | Select-Object -First 1

function Wait-WinRt($Operation, [Type]$ResultType) {
    $task = $asTask.MakeGenericMethod($ResultType).Invoke($null, @($Operation))
    $task.Wait()
    return $task.Result
}

$engine = [Windows.Media.Ocr.OcrEngine]::TryCreateFromUserProfileLanguages()
if (!$engine) { throw 'Windows OCR has no available recognition language.' }
[Console]::OutputEncoding = [Text.UTF8Encoding]::new($false)
$pages = @{}
function Get-ReadingScore([string]$Text) {
    $words = [regex]::Matches($Text, '(?i)\b(the|and|of|for|target[s]?|indicator[s]?|accomplishment[s]?|program[s]?|strategic|objectives|rating|goal|functions|submitted|students|approved|school|university)\b').Count
    return 60 * $words + [Math]::Min($Text.Length, 550)
}
foreach ($image in Get-ChildItem -LiteralPath $Directory -File -Filter 'page-*.jpg') {
    $file = Wait-WinRt ([Windows.Storage.StorageFile]::GetFileFromPathAsync($image.FullName)) ([Windows.Storage.StorageFile])
    $stream = Wait-WinRt ($file.OpenAsync([Windows.Storage.FileAccessMode]::Read)) ([Windows.Storage.Streams.IRandomAccessStream])
    try {
        $decoder = Wait-WinRt ([Windows.Graphics.Imaging.BitmapDecoder]::CreateAsync($stream)) ([Windows.Graphics.Imaging.BitmapDecoder])
        $bitmap = Wait-WinRt ($decoder.GetSoftwareBitmapAsync()) ([Windows.Graphics.Imaging.SoftwareBitmap])
        try {
            $result = Wait-WinRt ($engine.RecognizeAsync($bitmap)) ([Windows.Media.Ocr.OcrResult])
            $bestText = ($result.Lines | ForEach-Object Text) -join "`n"
        } finally { $bitmap.Dispose() }
        $bestScore = Get-ReadingScore $bestText
        if ($bestScore -lt 1100) {
            foreach ($rotation in @('Clockwise90', 'Clockwise270', 'Clockwise180')) {
                $transform = [Windows.Graphics.Imaging.BitmapTransform]::new()
                $transform.Rotation = $rotation
                $bitmap = Wait-WinRt ($decoder.GetSoftwareBitmapAsync(
                    [Windows.Graphics.Imaging.BitmapPixelFormat]::Bgra8,
                    [Windows.Graphics.Imaging.BitmapAlphaMode]::Ignore,
                    $transform,
                    [Windows.Graphics.Imaging.ExifOrientationMode]::IgnoreExifOrientation,
                    [Windows.Graphics.Imaging.ColorManagementMode]::DoNotColorManage
                )) ([Windows.Graphics.Imaging.SoftwareBitmap])
                try {
                    $result = Wait-WinRt ($engine.RecognizeAsync($bitmap)) ([Windows.Media.Ocr.OcrResult])
                    $text = ($result.Lines | ForEach-Object Text) -join "`n"
                    $score = Get-ReadingScore $text
                    if ($score -gt $bestScore) { $bestText = $text; $bestScore = $score }
                } finally { $bitmap.Dispose() }
                if ($bestScore -ge 1100) { break }
            }
        }
        $pages[$image.BaseName] = $bestText
    } finally { $stream.Dispose() }
}
ConvertTo-Json -InputObject $pages -Compress
