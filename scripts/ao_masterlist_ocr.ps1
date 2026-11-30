param([string]$SourceDirectory = 'C:\Users\Renz Michael\Downloads', [string]$OutputDirectory = 'outputs/ao-masterlist-2026', [int]$Scale = 1)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Runtime.WindowsRuntime
[void][Windows.Media.Ocr.OcrEngine, Windows.Foundation, ContentType=WindowsRuntime]
[void][Windows.Storage.StorageFile, Windows.Storage, ContentType=WindowsRuntime]
[void][Windows.Graphics.Imaging.BitmapDecoder, Windows.Foundation, ContentType=WindowsRuntime]
$asTask = [System.WindowsRuntimeSystemExtensions].GetMethods() | Where-Object { $_.Name -eq 'AsTask' -and $_.IsGenericMethod -and $_.GetParameters().Count -eq 1 -and $_.GetParameters()[0].ParameterType.Name -eq 'IAsyncOperation`1' } | Select-Object -First 1
function Await($operation, [Type]$resultType) {
    $task = $asTask.MakeGenericMethod($resultType).Invoke($null, @($operation))
    $task.Wait()
    return $task.Result
}
$engine = [Windows.Media.Ocr.OcrEngine]::TryCreateFromUserProfileLanguages()
$ids = @(
'809844000_3805509422920375_8954077416546296119',
'810118180_3805509426253708_8036558075057833759',
'810215241_3805509452920372_3304886782414034107',
'810051503_3805509862920331_100312132988171474',
'810090799_3805509776253673_3226815951764199014',
'810281337_3805509829587001_1891896095944118037',
'810051503_3805510072920310_859262623083847036',
'809844000_3805510219586962_5415718041248846568',
'810148857_3805510269586957_4072173150627521989',
'809585698_3805510376253613_3504085377671871132',
'811405153_3805510746253576_6516534046669158859',
'809876108_3805510799586904_4520655991432054412',
'810148855_3805510872920230_3561005397208126224',
'810051505_3805511306253520_2297719055869889021',
'809655875_3805511322920185_366852220666009181',
'810449086_3805511366253514_4140993964689087100',
'809876095_3805511916253459_406068187264868722',
'810350761_3805511969586787_4117140194976752123',
'800841942_3805511932920124_4350212624668328316',
'809729933_3805512189586765_7524962939176327464',
'809876105_3805512212920096_2273817767852933668',
'809729927_3805512239586760_5794253548749440074',
'809729927_3805512552920062_4050696039379835292',
'811616081_3805512699586714_7095426535524720744',
'810090800_3805512726253378_8662734011395027805',
'811437283_3805512789586705_7913316204101900611',
'810182236_3805513082920009_7817137810328627458',
'809909959_3805513126253338_1031800779692149052',
'810090796_3805513106253340_2036096421004657230'
)
New-Item -ItemType Directory -Force -Path $OutputDirectory | Out-Null
for ($i = 0; $i -lt $ids.Count; $i++) {
    $page = $i + 2
    $output = Join-Path $OutputDirectory "page-$page$(if ($Scale -gt 1) { '-scaled' }).json"
    if (Test-Path -LiteralPath $output) { continue }
    $path = Join-Path $SourceDirectory ($ids[$i] + '_n.jpg')
    $file = Await ([Windows.Storage.StorageFile]::GetFileFromPathAsync($path)) ([Windows.Storage.StorageFile])
    $stream = Await ($file.OpenReadAsync()) ([Windows.Storage.Streams.IRandomAccessStreamWithContentType])
    $decoder = Await ([Windows.Graphics.Imaging.BitmapDecoder]::CreateAsync($stream)) ([Windows.Graphics.Imaging.BitmapDecoder])
    $transform = New-Object Windows.Graphics.Imaging.BitmapTransform
    $transform.ScaledWidth = $decoder.PixelWidth * $Scale
    $transform.ScaledHeight = $decoder.PixelHeight * $Scale
    $bitmap = Await ($decoder.GetSoftwareBitmapAsync([Windows.Graphics.Imaging.BitmapPixelFormat]::Bgra8, [Windows.Graphics.Imaging.BitmapAlphaMode]::Ignore, $transform, [Windows.Graphics.Imaging.ExifOrientationMode]::IgnoreExifOrientation, [Windows.Graphics.Imaging.ColorManagementMode]::DoNotColorManage)) ([Windows.Graphics.Imaging.SoftwareBitmap])
    $result = Await ($engine.RecognizeAsync($bitmap)) ([Windows.Media.Ocr.OcrResult])
    $words = @($result.Lines | ForEach-Object { $_.Words | ForEach-Object { @{text=$_.Text; x=$_.BoundingRect.X/$Scale; y=$_.BoundingRect.Y/$Scale; w=$_.BoundingRect.Width/$Scale; h=$_.BoundingRect.Height/$Scale} } })
    @{page=$page; source=$path; width=$decoder.PixelWidth; height=$decoder.PixelHeight; words=$words} | ConvertTo-Json -Depth 6 | Set-Content -LiteralPath $output -Encoding UTF8
    $bitmap.Dispose()
    $stream.Dispose()
    Write-Output "Page $page extracted: $($words.Count) words"
}
