<#
.SYNOPSIS
    Build portable Merge HTML ZIP packages for Windows and macOS.

.DESCRIPTION
    Bundles PHP 8.3 portable runtimes, production Composer dependencies,
    Merge HTML core/server/tool/studio/reference & tutorial sites, the AI setup guide
    (ai/AI_SETUP_GUIDE.md), README.md / README.ja.md, and third-party license files into dist/packages/.

.EXAMPLE
    .\build\build-all.ps1
    .\build\build-all.ps1 -Version 1.0.0 -Target win-zip
    .\build\build-all.ps1 -Version 1.0.0 -Target mac-zip
#>
[CmdletBinding()]
param(
    [string]$Version = '',
    [ValidateSet('all', 'win-zip', 'mac-zip', 'mac-arm64', 'mac-x64')]
    [string]$Target = 'all',
    [string]$OutputDir = '',
    [string]$PhpMinor = '8.3',
    [switch]$SkipComposer,
    [string]$WinPhpZip = '',
    [string]$MacArm64PhpTar = '',
    [string]$MacX64PhpTar = '',
    [string]$MacArm64Url = '',
    [string]$MacX64Url = '',
    [string]$MacArm64Sha256 = '',
    [string]$MacX64Sha256 = '',
    [switch]$CleanStaging
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
Add-Type -AssemblyName System.IO.Compression.FileSystem

# Ensure TLS 1.2 on Windows PowerShell 5.1
try {
    [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
} catch {
}

$BuildDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$RepoRoot = (Resolve-Path (Join-Path $BuildDir '..')).Path
$CacheDir = Join-Path $BuildDir 'runtime-cache'
$StagingRoot = Join-Path $BuildDir 'staging'
if ([string]::IsNullOrWhiteSpace($OutputDir)) {
    $OutputDir = Join-Path $RepoRoot 'dist\packages'
}

function Write-Step([string]$Message) {
    Write-Host "==> $Message" -ForegroundColor Cyan
}

function Assert-Command([string]$Name) {
    if (-not (Get-Command $Name -ErrorAction SilentlyContinue)) {
        throw "Required command not found in PATH: $Name"
    }
}

function Invoke-NativeChecked([string]$FilePath, [string[]]$Arguments) {
    & $FilePath @Arguments | Out-Host
    if ($LASTEXITCODE -ne 0) {
        throw "Command failed with exit code ${LASTEXITCODE}: $FilePath $($Arguments -join ' ')"
    }
}

function Reset-Directory([string]$Path) {
    if (Test-Path -LiteralPath $Path) {
        Remove-Item -LiteralPath $Path -Recurse -Force
    }
    New-Item -ItemType Directory -Path $Path -Force | Out-Null
}

function Copy-TreeFiltered {
    param(
        [string]$Source,
        [string]$Destination,
        [string[]]$ExcludeDirNames = @('.git', 'tests', 'runtime', 'html', '__pycache__'),
        [string[]]$ExcludeFileNames = @('.DS_Store', 'Thumbs.db')
    )
    if (-not (Test-Path -LiteralPath $Source)) {
        throw "Source directory not found: $Source"
    }
    New-Item -ItemType Directory -Path $Destination -Force | Out-Null
    $srcResolved = (Resolve-Path -LiteralPath $Source).Path.TrimEnd('\', '/')

    $items = Get-ChildItem -LiteralPath $srcResolved -Recurse -Force
    foreach ($item in $items) {
        $rel = $item.FullName.Substring($srcResolved.Length).TrimStart('\', '/')
        $segments = $rel -split '[\\/]'
        $skip = $false
        if ($item.PSIsContainer) {
            foreach ($seg in $segments) {
                if ($ExcludeDirNames -contains $seg) {
                    $skip = $true
                    break
                }
            }
            if (-not $skip) {
                $dstDir = Join-Path $Destination $rel
                if (-not (Test-Path -LiteralPath $dstDir)) {
                    New-Item -ItemType Directory -Path $dstDir -Force | Out-Null
                }
            }
        } else {
            $parentSegs = if ($segments.Length -gt 1) { $segments[0..($segments.Length - 2)] } else { @() }
            foreach ($seg in $parentSegs) {
                if ($ExcludeDirNames -contains $seg) {
                    $skip = $true
                    break
                }
            }
            if (-not $skip -and ($ExcludeFileNames -contains $item.Name)) {
                $skip = $true
            }
            if (-not $skip) {
                $dstFile = Join-Path $Destination $rel
                $dstParent = Split-Path -Parent $dstFile
                if (-not (Test-Path -LiteralPath $dstParent)) {
                    New-Item -ItemType Directory -Path $dstParent -Force | Out-Null
                }
                Copy-Item -LiteralPath $item.FullName -Destination $dstFile -Force
            }
        }
    }
}

function Resolve-MergeHtmlVersion([string]$ExplicitVersion) {
    if (-not [string]::IsNullOrWhiteSpace($ExplicitVersion)) {
        return $ExplicitVersion.Trim()
    }
    $configPhp = Join-Path $RepoRoot 'mghcore\config.php'
    if (-not (Test-Path -LiteralPath $configPhp)) {
        throw "Could not find $configPhp to detect version."
    }
    $content = Get-Content -LiteralPath $configPhp -Raw -Encoding UTF8
    if ($content -match "MGH_SYSTEM_VER\s*=\s*'([^']+)'" -or $content -match 'MGH_SYSTEM_VER\s*=\s*"([^"]+)"' -or $content -match "define\(\s*'MGH_SYSTEM_VER'\s*,\s*'([^']+)'") {
        return $Matches[1]
    }
    throw "Could not parse MGH_SYSTEM_VER from $configPhp."
}

function Verify-Sha256([string]$FilePath, [string]$ExpectedSha256) {
    $actual = (Get-FileHash -LiteralPath $FilePath -Algorithm SHA256).Hash.ToLowerInvariant()
    if ([string]::IsNullOrWhiteSpace($ExpectedSha256)) {
        Write-Warning "SHA-256 verification skipped for $FilePath (computed: $actual). Pass -MacArm64Sha256 / -MacX64Sha256 for verified public releases."
        return
    }
    $expected = $ExpectedSha256.Trim().ToLowerInvariant()
    if ($actual -ne $expected) {
        throw "SHA-256 mismatch for $FilePath (expected $expected, got $actual)"
    }
}

function Download-WithCache {
    param(
        [string]$Url,
        [string]$CachePath,
        [string]$ExpectedSha256 = ''
    )
    New-Item -ItemType Directory -Path (Split-Path -Parent $CachePath) -Force | Out-Null
    if (Test-Path -LiteralPath $CachePath) {
        if (-not [string]::IsNullOrWhiteSpace($ExpectedSha256)) {
            $actual = (Get-FileHash -LiteralPath $CachePath -Algorithm SHA256).Hash.ToLowerInvariant()
            if ($actual -eq $ExpectedSha256.Trim().ToLowerInvariant()) {
                Write-Host "  Using cached file: $CachePath"
                return $CachePath
            }
            Write-Warning "Cached file hash mismatch; re-downloading: $CachePath"
            Remove-Item -LiteralPath $CachePath -Force
        } else {
            Write-Host "  Using cached file: $CachePath"
            return $CachePath
        }
    }

    Write-Host "  Downloading $Url ..."
    $tmpPath = "$CachePath.download"
    if (Test-Path -LiteralPath $tmpPath) {
        Remove-Item -LiteralPath $tmpPath -Force
    }
    Invoke-WebRequest -Uri $Url -OutFile $tmpPath -UseBasicParsing
    try {
        Verify-Sha256 -FilePath $tmpPath -ExpectedSha256 $ExpectedSha256
    } catch {
        Remove-Item -LiteralPath $tmpPath -Force -ErrorAction SilentlyContinue
        throw
    }
    Move-Item -LiteralPath $tmpPath -Destination $CachePath -Force
    return $CachePath
}

function Get-WindowsPhpRuntime([string]$Minor, [string]$OverrideZip) {
    if (-not [string]::IsNullOrWhiteSpace($OverrideZip)) {
        $resolved = (Resolve-Path -LiteralPath $OverrideZip).Path
        $ver = $Minor
        if ($resolved -match 'php-(\d+\.\d+\.\d+)') {
            $ver = $Matches[1]
        }
        return @{
            ArchivePath = $resolved
            PhpVersion  = $ver
        }
    }

    $metadataUrls = @(
        'https://windows.php.net/downloads/releases/releases.json',
        'https://downloads.php.net/~windows/releases/releases.json'
    )
    $meta = $null
    $baseUrl = 'https://windows.php.net/downloads/releases/'
    foreach ($u in $metadataUrls) {
        try {
            $resp = Invoke-RestMethod -Uri $u -UseBasicParsing
            if ($null -ne $resp) {
                $meta = $resp
                $baseUrl = $u.Substring(0, $u.LastIndexOf('/') + 1)
                break
            }
        } catch {
            Write-Warning "Failed to fetch $u : $($_.Exception.Message)"
        }
    }
    if ($null -eq $meta) {
        throw "Unable to fetch PHP Windows releases.json metadata."
    }

    $minorProp = $meta.PSObject.Properties[$Minor]
    if ($null -eq $minorProp) {
        throw "PHP minor version '$Minor' not found in releases.json."
    }
    $minorObj = $minorProp.Value
    $phpVer = [string]$minorObj.version

    $ntsEntry = $null
    foreach ($p in $minorObj.PSObject.Properties) {
        if ($p.Name -like 'nts-*-x64' -and $null -ne $p.Value.zip) {
            $ntsEntry = $p.Value
            break
        }
    }
    if ($null -eq $ntsEntry) {
        throw "Could not locate nts-*-x64 ZIP build for PHP $Minor in releases.json."
    }

    $zipName = [string]$ntsEntry.zip.path
    $zipSha256 = [string]$ntsEntry.zip.sha256
    $zipUrl = $baseUrl + $zipName
    $cachePath = Join-Path $CacheDir $zipName
    Download-WithCache -Url $zipUrl -CachePath $cachePath -ExpectedSha256 $zipSha256 | Out-Null

    return @{
        ArchivePath = $cachePath
        PhpVersion  = $phpVer
    }
}

function Get-MacPhpRuntime([string]$Arch, [string]$Url, [string]$OverrideTar, [string]$ExpectedSha256) {
    if (-not [string]::IsNullOrWhiteSpace($OverrideTar)) {
        $resolved = (Resolve-Path -LiteralPath $OverrideTar).Path
        Verify-Sha256 -FilePath $resolved -ExpectedSha256 $ExpectedSha256
        $ver = $PhpMinor
        if ($resolved -match 'php-(\d+\.\d+\.\d+)') {
            $ver = $Matches[1]
        }
        return @{
            ArchivePath = $resolved
            PhpVersion  = $ver
        }
    }

    $phpVer = $PhpMinor
    $downloadUrl = $Url
    $fileName = "php-${PhpMinor}-cli-macos-${Arch}.tar.gz"

    if ([string]::IsNullOrWhiteSpace($downloadUrl)) {
        $indexUrl = 'https://dl.static-php.dev/static-php-cli/common/'
        $html = (Invoke-WebRequest -Uri $indexUrl -UseBasicParsing).Content
        $pattern = "php-$([regex]::Escape($PhpMinor))\.(\d+)-cli-macos-$([regex]::Escape($Arch))\.tar\.gz"
        $matches = [regex]::Matches($html, $pattern)
        if ($matches.Count -eq 0) {
            throw "Could not find PHP $PhpMinor macOS $Arch build at $indexUrl"
        }
        $bestPatch = -1
        $bestFile = ''
        foreach ($m in $matches) {
            $patch = [int]$m.Groups[1].Value
            if ($patch -gt $bestPatch) {
                $bestPatch = $patch
                $bestFile = $m.Value
            }
        }
        $phpVer = "${PhpMinor}.${bestPatch}"
        $fileName = $bestFile
        $downloadUrl = $indexUrl + $bestFile
    } elseif ($downloadUrl -match 'php-(\d+\.\d+\.\d+)') {
        $phpVer = $Matches[1]
        $fileName = Split-Path -Leaf ([uri]$downloadUrl).AbsolutePath
    }

    $cachePath = Join-Path $CacheDir $fileName
    Download-WithCache -Url $downloadUrl -CachePath $cachePath -ExpectedSha256 $ExpectedSha256 | Out-Null
    return @{
        ArchivePath = $cachePath
        PhpVersion  = $phpVer
    }
}

function Build-CommonStaging([string]$CommonDir) {
    Write-Step "Preparing common application staging in $CommonDir"
    Reset-Directory $CommonDir

    # conf/mghserver.json & README.md / README.ja.md
    $confDir = Join-Path $CommonDir 'conf'
    New-Item -ItemType Directory -Path $confDir -Force | Out-Null
    Copy-Item -LiteralPath (Join-Path $RepoRoot 'conf\mghserver.json') -Destination (Join-Path $confDir 'mghserver.json') -Force
    Copy-Item -LiteralPath (Join-Path $RepoRoot 'README.md') -Destination (Join-Path $CommonDir 'README.md') -Force
    if (Test-Path -LiteralPath (Join-Path $RepoRoot 'README.ja.md')) {
        Copy-Item -LiteralPath (Join-Path $RepoRoot 'README.ja.md') -Destination (Join-Path $CommonDir 'README.ja.md') -Force
    }

    # Core app directories
    foreach ($dirName in @('mghcore', 'mghserver', 'mghtool')) {
        Copy-TreeFiltered -Source (Join-Path $RepoRoot $dirName) -Destination (Join-Path $CommonDir $dirName)
    }

    # mghstudio (exclude tests, vendor, composer.*)
    Copy-TreeFiltered `
        -Source (Join-Path $RepoRoot 'mghstudio') `
        -Destination (Join-Path $CommonDir 'mghstudio') `
        -ExcludeDirNames @('.git', 'tests', 'vendor', 'runtime', '__pycache__') `
        -ExcludeFileNames @('.DS_Store', 'Thumbs.db', 'composer.json', 'composer.lock')

    # Default bundled sample sites: sites/reference & sites/tutorial (clean runtime/html)
    Copy-TreeFiltered `
        -Source (Join-Path $RepoRoot 'sites\reference') `
        -Destination (Join-Path $CommonDir 'sites\reference') `
        -ExcludeDirNames @('.git', 'runtime', 'html', '__pycache__')

    Copy-TreeFiltered `
        -Source (Join-Path $RepoRoot 'sites\tutorial') `
        -Destination (Join-Path $CommonDir 'sites\tutorial') `
        -ExcludeDirNames @('.git', 'runtime', 'html', '__pycache__')

    # Production Composer dependencies (isolated in staging so repo dev deps stay intact)
    $composerCmd = Get-Command 'composer' -ErrorAction SilentlyContinue
    if (-not $SkipComposer -and $null -ne $composerCmd) {
        Write-Step "Installing production Composer dependencies (--no-dev) into staging"
        Copy-Item -LiteralPath (Join-Path $RepoRoot 'composer.json') -Destination (Join-Path $CommonDir 'composer.json') -Force
        if (Test-Path -LiteralPath (Join-Path $RepoRoot 'composer.lock')) {
            Copy-Item -LiteralPath (Join-Path $RepoRoot 'composer.lock') -Destination (Join-Path $CommonDir 'composer.lock') -Force
        }
        Push-Location $CommonDir
        try {
            Invoke-NativeChecked -FilePath $composerCmd.Source -Arguments @('install', '--no-dev', '--optimize-autoloader', '--no-interaction', '--prefer-dist')
        } finally {
            Pop-Location
        }
        Remove-Item -LiteralPath (Join-Path $CommonDir 'composer.json') -Force -ErrorAction SilentlyContinue
        Remove-Item -LiteralPath (Join-Path $CommonDir 'composer.lock') -Force -ErrorAction SilentlyContinue
    } else {
        Write-Step "Copying existing vendor/ into staging (SkipComposer or composer not found)"
        $repoVendor = Join-Path $RepoRoot 'vendor'
        if (-not (Test-Path -LiteralPath $repoVendor)) {
            throw "vendor/ directory not found at $repoVendor. Run composer install first."
        }
        Copy-TreeFiltered -Source $repoVendor -Destination (Join-Path $CommonDir 'vendor') -ExcludeDirNames @('.git', '__pycache__')
    }
}

function Deploy-AiSetupGuide([string]$StageDir, [string]$Platform) {
    $srcPath = Join-Path $BuildDir 'ai\AI_SETUP_GUIDE.md'
    if (-not (Test-Path -LiteralPath $srcPath)) {
        throw "AI setup guide not found: $srcPath"
    }
    $raw = [System.IO.File]::ReadAllText($srcPath, (New-Object System.Text.UTF8Encoding($false)))
    $normalized = $raw.Replace("`r`n", "`n").Replace("`r", "`n")
    if ($Platform -eq 'win') {
        $rendered = $normalized.Replace('{{MGHTOOL_CMD}}', '.\bin\mghtool.bat').Replace('{{MGHSTUDIO_CMD}}', '.\bin\mghstudio.bat').Replace('{{PHP_CMD}}', '.\runtime\php\php.exe')
    } else {
        $rendered = $normalized.Replace('{{MGHTOOL_CMD}}', './bin/mghtool').Replace('{{MGHSTUDIO_CMD}}', './bin/mghstudio').Replace('{{PHP_CMD}}', './runtime/php/php')
    }
    if ($rendered -match '\{\{[A-Z0-9_]+\}\}') {
        throw "Unresolved placeholder $($Matches[0]) in $srcPath"
    }
    $dstDir = Join-Path $StageDir 'ai'
    New-Item -ItemType Directory -Path $dstDir -Force | Out-Null
    $dstPath = Join-Path $dstDir 'AI_SETUP_GUIDE.md'
    [System.IO.File]::WriteAllText($dstPath, $rendered, (New-Object System.Text.UTF8Encoding($false)))
}

function Build-WindowsZip([string]$CommonDir, [string]$PkgVersion) {
    Write-Step "Building Windows x64 portable ZIP (v$PkgVersion)"
    $rt = Get-WindowsPhpRuntime -Minor $PhpMinor -OverrideZip $WinPhpZip
    $stageDir = Join-Path $StagingRoot 'win-x64'
    $phpExtract = Join-Path $StagingRoot 'tmp-php-win'
    Reset-Directory $stageDir
    Reset-Directory $phpExtract

    Copy-TreeFiltered -Source $CommonDir -Destination $stageDir -ExcludeDirNames @('.git', '__pycache__')

    # Extract minimal PHP runtime (php.exe, php8.dll / php8ts.dll, ext/php_mbstring.dll)
    [System.IO.Compression.ZipFile]::ExtractToDirectory($rt.ArchivePath, $phpExtract)
    $phpDst = Join-Path $stageDir 'runtime\php'
    $extDst = Join-Path $phpDst 'ext'
    New-Item -ItemType Directory -Path $extDst -Force | Out-Null

    $phpExe = Join-Path $phpExtract 'php.exe'
    if (-not (Test-Path -LiteralPath $phpExe)) {
        throw "php.exe not found in extracted archive: $($rt.ArchivePath)"
    }
    Copy-Item -LiteralPath $phpExe -Destination (Join-Path $phpDst 'php.exe') -Force

    $coreDll = Get-ChildItem -LiteralPath $phpExtract -Filter 'php8*.dll' | Where-Object { $_.Name -in @('php8.dll', 'php8ts.dll') } | Select-Object -First 1
    if ($null -eq $coreDll) {
        throw "php8.dll / php8ts.dll not found in extracted archive: $($rt.ArchivePath)"
    }
    Copy-Item -LiteralPath $coreDll.FullName -Destination (Join-Path $phpDst $coreDll.Name) -Force

    $mbstringDll = Join-Path $phpExtract 'ext\php_mbstring.dll'
    if (Test-Path -LiteralPath $mbstringDll) {
        Copy-Item -LiteralPath $mbstringDll -Destination (Join-Path $extDst 'php_mbstring.dll') -Force
    }

    # php.ini & Windows launchers
    Copy-Item -LiteralPath (Join-Path $BuildDir 'templates\php-win.ini') -Destination (Join-Path $phpDst 'php.ini') -Force
    Copy-Item -LiteralPath (Join-Path $BuildDir 'templates\win\MergeHtmlStudio.bat') -Destination (Join-Path $stageDir 'MergeHtmlStudio.bat') -Force
    Copy-Item -LiteralPath (Join-Path $BuildDir 'templates\win\MergeHtmlStudio-Stop.bat') -Destination (Join-Path $stageDir 'MergeHtmlStudio-Stop.bat') -Force
    $binDst = Join-Path $stageDir 'bin'
    New-Item -ItemType Directory -Path $binDst -Force | Out-Null
    Copy-Item -LiteralPath (Join-Path $BuildDir 'templates\win\mghtool.bat') -Destination (Join-Path $binDst 'mghtool.bat') -Force
    Copy-Item -LiteralPath (Join-Path $BuildDir 'templates\win\mghstudio.bat') -Destination (Join-Path $binDst 'mghstudio.bat') -Force

    # Deploy AI setup guide (ai/AI_SETUP_GUIDE.md)
    Deploy-AiSetupGuide -StageDir $stageDir -Platform 'win'

    # Generate licenses/
    $phpLicFile = Join-Path $phpExtract 'license.txt'
    $licArgs = @(
        (Join-Path $BuildDir 'generate-licenses.php'),
        "--project=$RepoRoot",
        "--out=$(Join-Path $stageDir 'licenses')",
        '--platform=win',
        "--php-version=$($rt.PhpVersion)"
    )
    if (Test-Path -LiteralPath $phpLicFile) {
        $licArgs += "--php-license=$phpLicFile"
    }
    Invoke-NativeChecked -FilePath 'php' -Arguments $licArgs

    # Pack ZIP
    $zipPath = Join-Path $OutputDir "MergeHtml-${PkgVersion}-win-x64.zip"
    Invoke-NativeChecked -FilePath 'php' -Arguments @(
        (Join-Path $BuildDir 'pack-zip.php'),
        "--source=$stageDir",
        "--output=$zipPath",
        '--prefix=MergeHtml'
    )

    Remove-Item -LiteralPath $phpExtract -Recurse -Force -ErrorAction SilentlyContinue
    return $zipPath
}

function Build-MacZip([string]$CommonDir, [string]$PkgVersion, [string]$ArchLabel, [string]$SpcArch, [string]$Url, [string]$OverrideTar, [string]$ExpectedSha256) {
    Write-Step "Building macOS $ArchLabel portable ZIP (v$PkgVersion)"
    Assert-Command 'tar'
    $rt = Get-MacPhpRuntime -Arch $SpcArch -Url $Url -OverrideTar $OverrideTar -ExpectedSha256 $ExpectedSha256

    $stageDir = Join-Path $StagingRoot "macos-$ArchLabel"
    $phpExtract = Join-Path $StagingRoot "tmp-php-mac-$ArchLabel"
    Reset-Directory $stageDir
    Reset-Directory $phpExtract

    Copy-TreeFiltered -Source $CommonDir -Destination $stageDir -ExcludeDirNames @('.git', '__pycache__')

    # Extract static PHP binary
    Invoke-NativeChecked -FilePath 'tar' -Arguments @('-xzf', $rt.ArchivePath, '-C', $phpExtract)
    $phpBin = Get-ChildItem -LiteralPath $phpExtract -Recurse -File | Where-Object { $_.Name -eq 'php' } | Select-Object -First 1
    if ($null -eq $phpBin) {
        throw "Static 'php' binary not found in archive: $($rt.ArchivePath)"
    }
    $phpDst = Join-Path $stageDir 'runtime\php'
    New-Item -ItemType Directory -Path $phpDst -Force | Out-Null
    Copy-Item -LiteralPath $phpBin.FullName -Destination (Join-Path $phpDst 'php') -Force

    # php.ini, README-macOS.txt & macOS launchers
    Copy-Item -LiteralPath (Join-Path $BuildDir 'templates\php-mac.ini') -Destination (Join-Path $phpDst 'php.ini') -Force
    Copy-Item -LiteralPath (Join-Path $BuildDir 'templates\README-macOS.txt') -Destination (Join-Path $stageDir 'README-macOS.txt') -Force
    Copy-Item -LiteralPath (Join-Path $BuildDir 'templates\mac\MergeHtmlStudio.command') -Destination (Join-Path $stageDir 'MergeHtmlStudio.command') -Force
    Copy-Item -LiteralPath (Join-Path $BuildDir 'templates\mac\MergeHtmlStudio-Stop.command') -Destination (Join-Path $stageDir 'MergeHtmlStudio-Stop.command') -Force
    $binDst = Join-Path $stageDir 'bin'
    New-Item -ItemType Directory -Path $binDst -Force | Out-Null
    Copy-Item -LiteralPath (Join-Path $BuildDir 'templates\mac\mghtool') -Destination (Join-Path $binDst 'mghtool') -Force
    Copy-Item -LiteralPath (Join-Path $BuildDir 'templates\mac\mghstudio') -Destination (Join-Path $binDst 'mghstudio') -Force

    # Deploy AI setup guide (ai/AI_SETUP_GUIDE.md)
    Deploy-AiSetupGuide -StageDir $stageDir -Platform 'mac'

    # Generate licenses/
    Invoke-NativeChecked -FilePath 'php' -Arguments @(
        (Join-Path $BuildDir 'generate-licenses.php'),
        "--project=$RepoRoot",
        "--out=$(Join-Path $stageDir 'licenses')",
        '--platform=mac',
        "--php-version=$($rt.PhpVersion)"
    )

    # Pack ZIP with Unix executable bits (+x)
    $zipPath = Join-Path $OutputDir "MergeHtml-${PkgVersion}-macos-${ArchLabel}.zip"
    Invoke-NativeChecked -FilePath 'php' -Arguments @(
        (Join-Path $BuildDir 'pack-zip.php'),
        "--source=$stageDir",
        "--output=$zipPath",
        '--prefix=MergeHtml',
        '--exec=MergeHtmlStudio.command,MergeHtmlStudio-Stop.command,bin/mghtool,bin/mghstudio,runtime/php/php'
    )

    Remove-Item -LiteralPath $phpExtract -Recurse -Force -ErrorAction SilentlyContinue
    return $zipPath
}

function Write-Sha256Sums([string]$OutDir, [string]$PkgVersion) {
    Write-Step "Generating SHA256SUMS.txt in $OutDir"
    $zips = Get-ChildItem -LiteralPath $OutDir -Filter "MergeHtml-${PkgVersion}-*.zip" -File | Sort-Object Name
    $lines = @()
    foreach ($z in $zips) {
        $hash = (Get-FileHash -LiteralPath $z.FullName -Algorithm SHA256).Hash.ToLowerInvariant()
        $lines += "$hash  $($z.Name)"
    }
    $sumFile = Join-Path $OutDir 'SHA256SUMS.txt'
    $utf8NoBom = New-Object System.Text.UTF8Encoding($false)
    [System.IO.File]::WriteAllText($sumFile, ($lines -join "`n") + "`n", $utf8NoBom)
    return $sumFile
}

# --- Main ---
Assert-Command 'php'
$PkgVersion = Resolve-MergeHtmlVersion $Version
New-Item -ItemType Directory -Path $OutputDir -Force | Out-Null
New-Item -ItemType Directory -Path $CacheDir -Force | Out-Null

Write-Step "Merge HTML Portable Package Builder (Version: $PkgVersion, Target: $Target)"

$CommonDir = Join-Path $StagingRoot 'common'
Build-CommonStaging $CommonDir

$builtFiles = @()
switch ($Target) {
    'all' {
        $builtFiles += Build-WindowsZip -CommonDir $CommonDir -PkgVersion $PkgVersion
        $builtFiles += Build-MacZip -CommonDir $CommonDir -PkgVersion $PkgVersion -ArchLabel 'arm64' -SpcArch 'aarch64' -Url $MacArm64Url -OverrideTar $MacArm64PhpTar -ExpectedSha256 $MacArm64Sha256
        $builtFiles += Build-MacZip -CommonDir $CommonDir -PkgVersion $PkgVersion -ArchLabel 'x64' -SpcArch 'x86_64' -Url $MacX64Url -OverrideTar $MacX64PhpTar -ExpectedSha256 $MacX64Sha256
    }
    'win-zip' {
        $builtFiles += Build-WindowsZip -CommonDir $CommonDir -PkgVersion $PkgVersion
    }
    'mac-zip' {
        $builtFiles += Build-MacZip -CommonDir $CommonDir -PkgVersion $PkgVersion -ArchLabel 'arm64' -SpcArch 'aarch64' -Url $MacArm64Url -OverrideTar $MacArm64PhpTar -ExpectedSha256 $MacArm64Sha256
        $builtFiles += Build-MacZip -CommonDir $CommonDir -PkgVersion $PkgVersion -ArchLabel 'x64' -SpcArch 'x86_64' -Url $MacX64Url -OverrideTar $MacX64PhpTar -ExpectedSha256 $MacX64Sha256
    }
    'mac-arm64' {
        $builtFiles += Build-MacZip -CommonDir $CommonDir -PkgVersion $PkgVersion -ArchLabel 'arm64' -SpcArch 'aarch64' -Url $MacArm64Url -OverrideTar $MacArm64PhpTar -ExpectedSha256 $MacArm64Sha256
    }
    'mac-x64' {
        $builtFiles += Build-MacZip -CommonDir $CommonDir -PkgVersion $PkgVersion -ArchLabel 'x64' -SpcArch 'x86_64' -Url $MacX64Url -OverrideTar $MacX64PhpTar -ExpectedSha256 $MacX64Sha256
    }
}

$sumFile = Write-Sha256Sums -OutDir $OutputDir -PkgVersion $PkgVersion

if ($CleanStaging) {
    Remove-Item -LiteralPath $StagingRoot -Recurse -Force -ErrorAction SilentlyContinue
}

Write-Step "Build complete! Artifacts in ${OutputDir}:"
foreach ($f in $builtFiles) {
    $sizeMb = [Math]::Round((Get-Item -LiteralPath $f).Length / 1MB, 2)
    Write-Host "  - $(Split-Path -Leaf $f) ($sizeMb MB)"
}
Write-Host "  - $(Split-Path -Leaf $sumFile)"
