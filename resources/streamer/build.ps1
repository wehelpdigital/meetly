# Builds LemonJuice Streamer (the Windows app that sends a meeting live to Facebook, YouTube, TikTok...)
# into public/downloads/windows/MeetlyStreamer.exe, with the C# compiler that is part of Windows. The file
# keeps its first name so copies already on people's computers update in place. It moved out of downloads/
# because Kaspersky's web check blocks that old address (the old address now redirects here). The icon is app.ico
# (made by qa/brand-assets.mjs from the LemonJuice mark):
#
#   powershell -ExecutionPolicy Bypass -File resources/streamer/build.ps1
#
# -Server is the LemonJuice site the app signs in to. Build it again when the site's address changes
# (apps already installed keep calling the old address, so keep that one working).
param(
    [string] $Server = 'https://meetly-production-8ijlnd.laravel.cloud',
    [string] $Out = ''
)
$ErrorActionPreference = 'Stop'
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$root = (Resolve-Path (Join-Path $here '..\..')).Path
if (-not $Out) { $Out = Join-Path $root 'public\downloads\windows\MeetlyStreamer.exe' }
New-Item -ItemType Directory -Force (Split-Path -Parent $Out) | Out-Null

$csc = Join-Path $env:WINDIR 'Microsoft.NET\Framework64\v4.0.30319\csc.exe'
$build = Join-Path ([System.IO.Path]::GetTempPath()) ('meetly-streamer-build-' + [guid]::NewGuid().ToString('N') + '.cs')
[System.IO.File]::WriteAllText($build, "namespace Meetly.Streamer { internal static class Build { public const string Server = `"$($Server.TrimEnd('/'))`"; } }")
try {
    & $csc /nologo /target:winexe /platform:anycpu /optimize+ /warn:4 /codepage:65001 "/out:$Out" `
        "/win32icon:$(Join-Path $here 'app.ico')" "/win32manifest:$(Join-Path $here 'app.manifest')" `
        /r:System.dll /r:System.Core.dll /r:System.Drawing.dll /r:System.Windows.Forms.dll /r:System.Web.Extensions.dll /r:System.Security.dll `
        $build (Join-Path $here 'App.cs') (Join-Path $here 'MainForm.cs') (Join-Path $here 'LocalServer.cs') (Join-Path $here 'Live.cs') (Join-Path $here 'Rtmp.cs') (Join-Path $here 'Setup.cs')
    if ($LASTEXITCODE -ne 0) { throw 'The app did not compile.' }
} finally {
    Remove-Item $build -ErrorAction SilentlyContinue
}
Get-Item $Out | Select-Object FullName, Length
