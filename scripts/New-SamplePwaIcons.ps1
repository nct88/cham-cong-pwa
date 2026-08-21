param(
    [string]$OutputDirectory = (Join-Path $PSScriptRoot '..\android')
)

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Drawing

$sizes = @(48, 72, 96, 144, 192, 512)
$background = [System.Drawing.Color]::FromArgb(255, 37, 99, 235)
$foreground = [System.Drawing.Color]::White

if (-not (Test-Path -LiteralPath $OutputDirectory)) {
    New-Item -ItemType Directory -Path $OutputDirectory | Out-Null
}

foreach ($size in $sizes) {
    $bitmap = New-Object System.Drawing.Bitmap $size, $size
    $graphics = [System.Drawing.Graphics]::FromImage($bitmap)
    $graphics.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
    $graphics.PixelOffsetMode = [System.Drawing.Drawing2D.PixelOffsetMode]::HighQuality
    $graphics.Clear($background)

    $stroke = [Math]::Max(2, [int][Math]::Round($size / 14.0))
    $pen = New-Object System.Drawing.Pen $foreground, $stroke
    $pen.StartCap = [System.Drawing.Drawing2D.LineCap]::Round
    $pen.EndCap = [System.Drawing.Drawing2D.LineCap]::Round
    $pen.LineJoin = [System.Drawing.Drawing2D.LineJoin]::Round

    $margin = [int][Math]::Round($size * 0.22)
    $diameter = $size - (2 * $margin)
    $graphics.DrawEllipse($pen, $margin, $margin, $diameter, $diameter)

    $center = $size / 2.0
    $hourLen = $size * 0.16
    $minuteLen = $size * 0.22
    $graphics.DrawLine($pen, $center, $center, $center, [float]($center - $hourLen))
    $graphics.DrawLine($pen, $center, $center, [float]($center + $minuteLen), [float]($center + $size * 0.02))

    $hub = [Math]::Max(2, [int][Math]::Round($size / 22.0))
    $brush = New-Object System.Drawing.SolidBrush $foreground
    $graphics.FillEllipse($brush, [float]($center - $hub), [float]($center - $hub), [float]($hub * 2), [float]($hub * 2))

    $path = Join-Path $OutputDirectory "android-launchericon-$size-$size.png"
    $bitmap.Save($path, [System.Drawing.Imaging.ImageFormat]::Png)

    $brush.Dispose()
    $pen.Dispose()
    $graphics.Dispose()
    $bitmap.Dispose()
}
