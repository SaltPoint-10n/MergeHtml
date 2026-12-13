#!/usr/bin/env bash
set -euo pipefail

# Build portable Merge HTML ZIP packages for Windows and macOS (macOS / Linux host).
# Usage:
#   ./build/build-all.sh [--version 1.0.0] [--target all|win-zip|mac-zip|mac-arm64|mac-x64]

BUILD_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO_ROOT="$(cd "${BUILD_DIR}/.." && pwd)"
CACHE_DIR="${BUILD_DIR}/runtime-cache"
STAGING_ROOT="${BUILD_DIR}/staging"

VERSION=""
TARGET="all"
OUTPUT_DIR="${REPO_ROOT}/dist/packages"
PHP_MINOR="8.3"
SKIP_COMPOSER=0
WIN_PHP_ZIP=""
MAC_ARM64_PHP_TAR=""
MAC_X64_PHP_TAR=""
MAC_ARM64_URL=""
MAC_X64_URL=""
MAC_ARM64_SHA256=""
MAC_X64_SHA256=""
CLEAN_STAGING=0

usage() {
  cat <<EOF
Usage: $0 [options]
  --version <ver>            Package version (default: parsed from mghcore/config.php)
  --target <target>          all | win-zip | mac-zip | mac-arm64 | mac-x64 (default: all)
  --output-dir <dir>         Output directory (default: dist/packages)
  --php-minor <ver>          PHP minor version (default: 8.3)
  --skip-composer            Copy existing vendor/ instead of running composer install --no-dev
  --win-php-zip <path>       Use local Windows PHP NTS x64 ZIP archive
  --mac-arm64-php-tar <path> Use local macOS arm64 static PHP tar.gz archive
  --mac-x64-php-tar <path>   Use local macOS x64 static PHP tar.gz archive
  --mac-arm64-url <url>      Override macOS arm64 static PHP download URL
  --mac-x64-url <url>        Override macOS x64 static PHP download URL
  --mac-arm64-sha256 <hex>   Expected SHA-256 for macOS arm64 archive
  --mac-x64-sha256 <hex>     Expected SHA-256 for macOS x64 archive
  --clean-staging            Remove build/staging after build
  -h, --help                 Show this help
EOF
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --version) VERSION="$2"; shift 2 ;;
    --target) TARGET="$2"; shift 2 ;;
    --output-dir) OUTPUT_DIR="$2"; shift 2 ;;
    --php-minor) PHP_MINOR="$2"; shift 2 ;;
    --skip-composer) SKIP_COMPOSER=1; shift ;;
    --win-php-zip) WIN_PHP_ZIP="$2"; shift 2 ;;
    --mac-arm64-php-tar) MAC_ARM64_PHP_TAR="$2"; shift 2 ;;
    --mac-x64-php-tar) MAC_X64_PHP_TAR="$2"; shift 2 ;;
    --mac-arm64-url) MAC_ARM64_URL="$2"; shift 2 ;;
    --mac-x64-url) MAC_X64_URL="$2"; shift 2 ;;
    --mac-arm64-sha256) MAC_ARM64_SHA256="$2"; shift 2 ;;
    --mac-x64-sha256) MAC_X64_SHA256="$2"; shift 2 ;;
    --clean-staging) CLEAN_STAGING=1; shift ;;
    -h|--help) usage; exit 0 ;;
    *) echo "Error: unknown option: $1" >&2; usage; exit 1 ;;
  esac
done

case "${TARGET}" in
  all|win-zip|mac-zip|mac-arm64|mac-x64) ;;
  *) echo "Error: invalid --target '${TARGET}'" >&2; exit 1 ;;
esac

step() {
  printf '==> %s\n' "$1"
}

require_cmd() {
  if ! command -v "$1" >/dev/null 2>&1; then
    echo "Error: required command not found in PATH: $1" >&2
    exit 1
  fi
}

calc_sha256() {
  local file="$1"
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "${file}" | awk '{print tolower($1)}'
  elif command -v shasum >/dev/null 2>&1; then
    shasum -a 256 "${file}" | awk '{print tolower($1)}'
  else
    php -r 'echo hash_file("sha256", $argv[1]);' "${file}"
  fi
}

verify_sha256() {
  local file="$1"
  local expected="$2"
  local actual
  actual="$(calc_sha256 "${file}")"
  if [[ -z "${expected}" ]]; then
    echo "Warning: SHA-256 verification skipped for ${file} (computed: ${actual}). Pass --mac-arm64-sha256 / --mac-x64-sha256 for verified public releases." >&2
    return 0
  fi
  local exp_lower
  exp_lower="$(printf '%s' "${expected}" | tr '[:upper:]' '[:lower:]')"
  if [[ "${actual}" != "${exp_lower}" ]]; then
    echo "Error: SHA-256 mismatch for ${file} (expected ${exp_lower}, got ${actual})" >&2
    return 1
  fi
}

download_with_cache() {
  local url="$1"
  local cache_path="$2"
  local expected_sha="$3"
  mkdir -p "$(dirname "${cache_path}")"
  if [[ -f "${cache_path}" ]]; then
    if [[ -n "${expected_sha}" ]]; then
      if verify_sha256 "${cache_path}" "${expected_sha}"; then
        echo "  Using cached file: ${cache_path}"
        return 0
      fi
      echo "  Cached file hash mismatch; re-downloading: ${cache_path}" >&2
      rm -f "${cache_path}"
    else
      echo "  Using cached file: ${cache_path}"
      return 0
    fi
  fi

  require_cmd curl
  echo "  Downloading ${url} ..."
  local tmp_path="${cache_path}.download"
  rm -f "${tmp_path}"
  curl -fSL "${url}" -o "${tmp_path}"
  if ! verify_sha256 "${tmp_path}" "${expected_sha}"; then
    rm -f "${tmp_path}"
    exit 1
  fi
  mv -f "${tmp_path}" "${cache_path}"
}

resolve_version() {
  if [[ -n "${VERSION}" ]]; then
    printf '%s' "${VERSION}"
    return 0
  fi
  php -r '
    $c = file_get_contents($argv[1]);
    if (preg_match("/MGH_SYSTEM_VER\s*=\s*[\x27\"]([^\x27\"]+)[\x27\"]/", $c, $m)
        || preg_match("/define\(\s*[\x27\"]MGH_SYSTEM_VER[\x27\"]\s*,\s*[\x27\"]([^\x27\"]+)[\x27\"]/", $c, $m)) {
      echo $m[1];
      exit(0);
    }
    fwrite(STDERR, "Could not parse MGH_SYSTEM_VER\n");
    exit(1);
  ' "${REPO_ROOT}/mghcore/config.php"
}

copy_tree_filtered() {
  local src="$1"
  local dst="$2"
  local exclude_dirs="${3:-.git,tests,runtime,html,__pycache__}"
  local exclude_files="${4:-.DS_Store,Thumbs.db}"
  php -r '
    [$src, $dst, $exDirsRaw, $exFilesRaw] = array_slice($argv, 1);
    $exDirs = array_filter(explode(",", $exDirsRaw));
    $exFiles = array_filter(explode(",", $exFilesRaw));
    $srcReal = rtrim(realpath($src), "/\\");
    if (!$srcReal || !is_dir($srcReal)) { fwrite(STDERR, "Source not found: $src\n"); exit(1); }
    @mkdir($dst, 0777, true);
    $it = new RecursiveIteratorIterator(
      new RecursiveDirectoryIterator($srcReal, FilesystemIterator::SKIP_DOTS),
      RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
      $rel = ltrim(substr($item->getPathname(), strlen($srcReal)), "/\\");
      $segs = preg_split("#[/\\\\]#", $rel);
      $skip = false;
      if ($item->isDir()) {
        foreach ($segs as $s) { if (in_array($s, $exDirs, true)) { $skip = true; break; } }
        if (!$skip) { @mkdir($dst . "/" . $rel, 0777, true); }
      } else {
        $parentSegs = array_slice($segs, 0, -1);
        foreach ($parentSegs as $s) { if (in_array($s, $exDirs, true)) { $skip = true; break; } }
        if (!$skip && in_array($item->getFilename(), $exFiles, true)) { $skip = true; }
        if (!$skip) {
          $target = $dst . "/" . $rel;
          @mkdir(dirname($target), 0777, true);
          copy($item->getPathname(), $target);
        }
      }
    }
  ' "${src}" "${dst}" "${exclude_dirs}" "${exclude_files}"
}

build_common_staging() {
  local common_dir="$1"
  step "Preparing common application staging in ${common_dir}"
  rm -rf "${common_dir}"
  mkdir -p "${common_dir}/conf"
  cp "${REPO_ROOT}/conf/mghserver.json" "${common_dir}/conf/mghserver.json"
  cp "${REPO_ROOT}/README.md" "${common_dir}/README.md"
  if [[ -f "${REPO_ROOT}/README.ja.md" ]]; then
    cp "${REPO_ROOT}/README.ja.md" "${common_dir}/README.ja.md"
  fi

  copy_tree_filtered "${REPO_ROOT}/mghcore" "${common_dir}/mghcore"
  copy_tree_filtered "${REPO_ROOT}/mghserver" "${common_dir}/mghserver"
  copy_tree_filtered "${REPO_ROOT}/mghtool" "${common_dir}/mghtool"
  copy_tree_filtered "${REPO_ROOT}/mghstudio" "${common_dir}/mghstudio" ".git,tests,vendor,runtime,__pycache__" ".DS_Store,Thumbs.db,composer.json,composer.lock"
  copy_tree_filtered "${REPO_ROOT}/sites/reference" "${common_dir}/sites/reference" ".git,runtime,html,__pycache__"
  copy_tree_filtered "${REPO_ROOT}/sites/tutorial" "${common_dir}/sites/tutorial" ".git,runtime,html,__pycache__"

  if [[ "${SKIP_COMPOSER}" -eq 0 ]] && command -v composer >/dev/null 2>&1; then
    step "Installing production Composer dependencies (--no-dev) into staging"
    cp "${REPO_ROOT}/composer.json" "${common_dir}/composer.json"
    if [[ -f "${REPO_ROOT}/composer.lock" ]]; then
      cp "${REPO_ROOT}/composer.lock" "${common_dir}/composer.lock"
    fi
    (cd "${common_dir}" && composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist)
    rm -f "${common_dir}/composer.json" "${common_dir}/composer.lock"
  else
    step "Copying existing vendor/ into staging"
    if [[ ! -d "${REPO_ROOT}/vendor" ]]; then
      echo "Error: vendor/ not found at ${REPO_ROOT}/vendor. Run composer install first." >&2
      exit 1
    fi
    copy_tree_filtered "${REPO_ROOT}/vendor" "${common_dir}/vendor" ".git,__pycache__"
  fi
}

deploy_ai_setup_guide() {
  local stage_dir="$1"
  local platform="$2"
  php -r '
    [$src, $dst, $platform] = array_slice($argv, 1);
    if (!is_file($src)) { fwrite(STDERR, "AI setup guide not found: $src\n"); exit(1); }
    $raw = file_get_contents($src);
    if (str_starts_with($raw, "\xEF\xBB\xBF")) { $raw = substr($raw, 3); }
    $norm = str_replace(["\r\n", "\r"], "\n", $raw);
    $rep = $platform === "win"
      ? ["{{MGHTOOL_CMD}}" => ".\\bin\\mghtool.bat", "{{MGHSTUDIO_CMD}}" => ".\\bin\\mghstudio.bat", "{{PHP_CMD}}" => ".\\runtime\\php\\php.exe"]
      : ["{{MGHTOOL_CMD}}" => "./bin/mghtool", "{{MGHSTUDIO_CMD}}" => "./bin/mghstudio", "{{PHP_CMD}}" => "./runtime/php/php"];
    $out = strtr($norm, $rep);
    if (preg_match("/\{\{[A-Z0-9_]+\}\}/", $out, $m) === 1) {
      fwrite(STDERR, "Unresolved placeholder {$m[0]} in $src\n"); exit(1);
    }
    @mkdir(dirname($dst), 0777, true);
    file_put_contents($dst, $out);
  ' "${BUILD_DIR}/ai/AI_SETUP_GUIDE.md" "${stage_dir}/ai/AI_SETUP_GUIDE.md" "${platform}"
}

build_windows_zip() {
  local common_dir="$1"
  local pkg_ver="$2"
  step "Building Windows x64 portable ZIP (v${pkg_ver})"

  local archive_path=""
  local php_ver="${PHP_MINOR}"
  if [[ -n "${WIN_PHP_ZIP}" ]]; then
    archive_path="${WIN_PHP_ZIP}"
    if [[ "${archive_path}" =~ php-([0-9]+\.[0-9]+\.[0-9]+) ]]; then
      php_ver="${BASH_REMATCH[1]}"
    fi
  else
    require_cmd curl
    local meta_json="${STAGING_ROOT}/releases.json"
    mkdir -p "${STAGING_ROOT}"
    local base_url="https://windows.php.net/downloads/releases/"
    if ! curl -fSL "${base_url}releases.json" -o "${meta_json}"; then
      base_url="https://downloads.php.net/~windows/releases/"
      curl -fSL "${base_url}releases.json" -o "${meta_json}"
    fi
    local parsed
    parsed="$(php -r '
      $meta = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
      $minor = $argv[2];
      if (!isset($meta[$minor])) { fwrite(STDERR, "PHP $minor not found\n"); exit(1); }
      $ver = $meta[$minor]["version"] ?? $minor;
      foreach ($meta[$minor] as $k => $v) {
        if (preg_match("/^nts-.*-x64$/", (string)$k) && isset($v["zip"]["path"])) {
          echo $ver . "\t" . $v["zip"]["path"] . "\t" . ($v["zip"]["sha256"] ?? "");
          exit(0);
        }
      }
      fwrite(STDERR, "nts-*-x64 not found\n");
      exit(1);
    ' "${meta_json}" "${PHP_MINOR}")"
    IFS=$'\t' read -r php_ver zip_name zip_sha <<< "${parsed}"
    archive_path="${CACHE_DIR}/${zip_name}"
    download_with_cache "${base_url}${zip_name}" "${archive_path}" "${zip_sha}"
  fi

  local stage_dir="${STAGING_ROOT}/win-x64"
  local php_extract="${STAGING_ROOT}/tmp-php-win"
  rm -rf "${stage_dir}" "${php_extract}"
  mkdir -p "${stage_dir}" "${php_extract}"

  copy_tree_filtered "${common_dir}" "${stage_dir}" ".git,__pycache__"

  if command -v unzip >/dev/null 2>&1; then
    unzip -q "${archive_path}" -d "${php_extract}"
  else
    php -r '
      $z = new ZipArchive();
      if ($z->open($argv[1]) !== true) { exit(1); }
      $z->extractTo($argv[2]);
      $z->close();
    ' "${archive_path}" "${php_extract}"
  fi

  mkdir -p "${stage_dir}/runtime/php/ext" "${stage_dir}/bin"
  cp "${php_extract}/php.exe" "${stage_dir}/runtime/php/php.exe"
  if [[ -f "${php_extract}/php8.dll" ]]; then
    cp "${php_extract}/php8.dll" "${stage_dir}/runtime/php/php8.dll"
  elif [[ -f "${php_extract}/php8ts.dll" ]]; then
    cp "${php_extract}/php8ts.dll" "${stage_dir}/runtime/php/php8ts.dll"
  else
    echo "Error: php8.dll / php8ts.dll not found in ${archive_path}" >&2
    exit 1
  fi
  if [[ -f "${php_extract}/ext/php_mbstring.dll" ]]; then
    cp "${php_extract}/ext/php_mbstring.dll" "${stage_dir}/runtime/php/ext/php_mbstring.dll"
  fi

  cp "${BUILD_DIR}/templates/php-win.ini" "${stage_dir}/runtime/php/php.ini"
  cp "${BUILD_DIR}/templates/win/MergeHtmlStudio.bat" "${stage_dir}/MergeHtmlStudio.bat"
  cp "${BUILD_DIR}/templates/win/MergeHtmlStudio-Stop.bat" "${stage_dir}/MergeHtmlStudio-Stop.bat"
  cp "${BUILD_DIR}/templates/win/mghtool.bat" "${stage_dir}/bin/mghtool.bat"
  cp "${BUILD_DIR}/templates/win/mghstudio.bat" "${stage_dir}/bin/mghstudio.bat"

  deploy_ai_setup_guide "${stage_dir}" "win"

  local lic_args=("--project=${REPO_ROOT}" "--out=${stage_dir}/licenses" "--platform=win" "--php-version=${php_ver}")
  if [[ -f "${php_extract}/license.txt" ]]; then
    lic_args+=("--php-license=${php_extract}/license.txt")
  fi
  php "${BUILD_DIR}/generate-licenses.php" "${lic_args[@]}"

  local zip_out="${OUTPUT_DIR}/MergeHtml-${pkg_ver}-win-x64.zip"
  php "${BUILD_DIR}/pack-zip.php" --source="${stage_dir}" --output="${zip_out}" --prefix=MergeHtml

  rm -rf "${php_extract}"
  BUILT_FILES+=("${zip_out}")
}

build_mac_zip() {
  local common_dir="$1"
  local pkg_ver="$2"
  local arch_label="$3"
  local spc_arch="$4"
  local url="$5"
  local override_tar="$6"
  local expected_sha="$7"

  step "Building macOS ${arch_label} portable ZIP (v${pkg_ver})"
  require_cmd tar

  local archive_path=""
  local php_ver="${PHP_MINOR}"
  if [[ -n "${override_tar}" ]]; then
    archive_path="${override_tar}"
    verify_sha256 "${archive_path}" "${expected_sha}"
    if [[ "${archive_path}" =~ php-([0-9]+\.[0-9]+\.[0-9]+) ]]; then
      php_ver="${BASH_REMATCH[1]}"
    fi
  else
    local download_url="${url}"
    local file_name="php-${PHP_MINOR}-cli-macos-${spc_arch}.tar.gz"
    if [[ -z "${download_url}" ]]; then
      require_cmd curl
      local index_url="https://dl.static-php.dev/static-php-cli/common/"
      local index_html="${STAGING_ROOT}/spc-index.html"
      mkdir -p "${STAGING_ROOT}"
      curl -fSL "${index_url}" -o "${index_html}"
      local resolved
      resolved="$(php -r '
        $html = file_get_contents($argv[1]);
        $minor = preg_quote($argv[2], "/");
        $arch = preg_quote($argv[3], "/");
        if (!preg_match_all("/php-{$minor}\.(\d+)-cli-macos-{$arch}\.tar\.gz/", $html, $m, PREG_SET_ORDER)) {
          fwrite(STDERR, "No matching SPC macOS build found\n");
          exit(1);
        }
        $bestPatch = -1;
        $bestFile = "";
        foreach ($m as $row) {
          $p = (int)$row[1];
          if ($p > $bestPatch) { $bestPatch = $p; $bestFile = $row[0]; }
        }
        echo $argv[2] . "." . $bestPatch . "\t" . $bestFile;
      ' "${index_html}" "${PHP_MINOR}" "${spc_arch}")"
      IFS=$'\t' read -r php_ver file_name <<< "${resolved}"
      download_url="${index_url}${file_name}"
    elif [[ "${download_url}" =~ php-([0-9]+\.[0-9]+\.[0-9]+) ]]; then
      php_ver="${BASH_REMATCH[1]}"
      file_name="$(basename "${download_url}")"
    fi
    archive_path="${CACHE_DIR}/${file_name}"
    download_with_cache "${download_url}" "${archive_path}" "${expected_sha}"
  fi

  local stage_dir="${STAGING_ROOT}/macos-${arch_label}"
  local php_extract="${STAGING_ROOT}/tmp-php-mac-${arch_label}"
  rm -rf "${stage_dir}" "${php_extract}"
  mkdir -p "${stage_dir}" "${php_extract}"

  copy_tree_filtered "${common_dir}" "${stage_dir}" ".git,__pycache__"

  tar -xzf "${archive_path}" -C "${php_extract}"
  local php_bin
  php_bin="$(find "${php_extract}" -type f -name php | head -n 1)"
  if [[ -z "${php_bin}" ]]; then
    echo "Error: static 'php' binary not found in ${archive_path}" >&2
    exit 1
  fi

  mkdir -p "${stage_dir}/runtime/php" "${stage_dir}/bin"
  cp "${php_bin}" "${stage_dir}/runtime/php/php"
  cp "${BUILD_DIR}/templates/php-mac.ini" "${stage_dir}/runtime/php/php.ini"
  cp "${BUILD_DIR}/templates/README-macOS.txt" "${stage_dir}/README-macOS.txt"
  cp "${BUILD_DIR}/templates/mac/MergeHtmlStudio.command" "${stage_dir}/MergeHtmlStudio.command"
  cp "${BUILD_DIR}/templates/mac/MergeHtmlStudio-Stop.command" "${stage_dir}/MergeHtmlStudio-Stop.command"
  cp "${BUILD_DIR}/templates/mac/mghtool" "${stage_dir}/bin/mghtool"
  cp "${BUILD_DIR}/templates/mac/mghstudio" "${stage_dir}/bin/mghstudio"

  deploy_ai_setup_guide "${stage_dir}" "mac"
  php "${BUILD_DIR}/generate-licenses.php" --project="${REPO_ROOT}" --out="${stage_dir}/licenses" --platform=mac --php-version="${php_ver}"

  local zip_out="${OUTPUT_DIR}/MergeHtml-${pkg_ver}-macos-${arch_label}.zip"
  php "${BUILD_DIR}/pack-zip.php" \
    --source="${stage_dir}" \
    --output="${zip_out}" \
    --prefix=MergeHtml \
    --exec="MergeHtmlStudio.command,MergeHtmlStudio-Stop.command,bin/mghtool,bin/mghstudio,runtime/php/php"

  rm -rf "${php_extract}"
  BUILT_FILES+=("${zip_out}")
}

write_sha256sums() {
  local out_dir="$1"
  local pkg_ver="$2"
  step "Generating SHA256SUMS.txt in ${out_dir}"
  local sum_file="${out_dir}/SHA256SUMS.txt"
  : > "${sum_file}"
  for f in "${out_dir}/MergeHtml-${pkg_ver}-"*.zip; do
    [[ -f "${f}" ]] || continue
    local h
    h="$(calc_sha256 "${f}")"
    printf '%s  %s\n' "${h}" "$(basename "${f}")" >> "${sum_file}"
  done
}

# --- Main ---
require_cmd php
PKG_VERSION="$(resolve_version)"
mkdir -p "${OUTPUT_DIR}" "${CACHE_DIR}"

step "Merge HTML Portable Package Builder (Version: ${PKG_VERSION}, Target: ${TARGET})"

COMMON_DIR="${STAGING_ROOT}/common"
build_common_staging "${COMMON_DIR}"

BUILT_FILES=()
case "${TARGET}" in
  all)
    build_windows_zip "${COMMON_DIR}" "${PKG_VERSION}"
    build_mac_zip "${COMMON_DIR}" "${PKG_VERSION}" "arm64" "aarch64" "${MAC_ARM64_URL}" "${MAC_ARM64_PHP_TAR}" "${MAC_ARM64_SHA256}"
    build_mac_zip "${COMMON_DIR}" "${PKG_VERSION}" "x64" "x86_64" "${MAC_X64_URL}" "${MAC_X64_PHP_TAR}" "${MAC_X64_SHA256}"
    ;;
  win-zip)
    build_windows_zip "${COMMON_DIR}" "${PKG_VERSION}"
    ;;
  mac-zip)
    build_mac_zip "${COMMON_DIR}" "${PKG_VERSION}" "arm64" "aarch64" "${MAC_ARM64_URL}" "${MAC_ARM64_PHP_TAR}" "${MAC_ARM64_SHA256}"
    build_mac_zip "${COMMON_DIR}" "${PKG_VERSION}" "x64" "x86_64" "${MAC_X64_URL}" "${MAC_X64_PHP_TAR}" "${MAC_X64_SHA256}"
    ;;
  mac-arm64)
    build_mac_zip "${COMMON_DIR}" "${PKG_VERSION}" "arm64" "aarch64" "${MAC_ARM64_URL}" "${MAC_ARM64_PHP_TAR}" "${MAC_ARM64_SHA256}"
    ;;
  mac-x64)
    build_mac_zip "${COMMON_DIR}" "${PKG_VERSION}" "x64" "x86_64" "${MAC_X64_URL}" "${MAC_X64_PHP_TAR}" "${MAC_X64_SHA256}"
    ;;
esac

write_sha256sums "${OUTPUT_DIR}" "${PKG_VERSION}"

if [[ "${CLEAN_STAGING}" -eq 1 ]]; then
  rm -rf "${STAGING_ROOT}"
fi

step "Build complete! Artifacts in ${OUTPUT_DIR}:"
for f in "${BUILT_FILES[@]}"; do
  printf '  - %s\n' "$(basename "${f}")"
done
printf '  - SHA256SUMS.txt\n'
