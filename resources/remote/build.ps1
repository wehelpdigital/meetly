# Builds LemonJuice Remote Control (the Windows app that lets someone in a meeting use this computer's mouse and
# keyboard, after the person here allows it) into public/downloads/windows/LemonJuiceRemote.exe, with the C#
# compiler that is part of Windows. The icon is LemonJuice Streamer's (resources/streamer/app.ico):
#
#   powershell -ExecutionPolicy Bypass -File resources/remote/build.ps1
#
# -Server is the site the app was built for; -Sites are the other LemonJuice addresses whose meeting pages may use
# it. Build it again when the site's address changes, and bump App.Version with meetly.remote.app_version.
param(
    [string] $Server = 'https://meetly-production-8ijlnd.laravel.cloud',
    [string] $Sites = 'https://lemonjuice.io https://www.lemonjuice.io',
    [string] $Out = ''
)
$ErrorActionPreference = 'Stop'
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$root = (Resolve-Path (Join-Path $here '..\..')).Path
if (-not $Out) { $Out = Join-Path $root 'public\downloads\windows\LemonJuiceRemote.exe' }
New-Item -ItemType Directory -Force (Split-Path -Parent $Out) | Out-Null

$csc = Join-Path $env:WINDIR 'Microsoft.NET\Framework64\v4.0.30319\csc.exe'
$build = Join-Path ([System.IO.Path]::GetTempPath()) ('lemonjuice-remote-build-' + [guid]::NewGuid().ToString('N') + '.cs')
[System.IO.File]::WriteAllText($build, "namespace Meetly.Remote { internal static class Build { public const string Server = `"$($Server.TrimEnd('/'))`"; public const string Sites = `"$Sites`"; } }")
try {
    & $csc /nologo /target:winexe /platform:anycpu /optimize+ /warn:4 /codepage:65001 "/out:$Out" `
        "/win32icon:$(Join-Path $root 'resources\streamer\app.ico')" "/win32manifest:$(Join-Path $here 'app.manifest')" `
        /r:System.dll /r:System.Core.dll /r:System.Drawing.dll /r:System.Windows.Forms.dll /r:System.Web.Extensions.dll `
        $build (Join-Path $here 'App.cs') (Join-Path $here 'MainForm.cs') (Join-Path $here 'LocalServer.cs') (Join-Path $here 'Input.cs')
    if ($LASTEXITCODE -ne 0) { throw 'The app did not compile.' }
} finally {
    Remove-Item $build -ErrorAction SilentlyContinue
}
Get-Item $Out | Select-Object FullName, Length
