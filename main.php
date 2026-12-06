<?php
class e_ffmpeg{
    private static $url = 'https://www.gyan.dev/ffmpeg/builds/ffmpeg-release-full.7z';
    private static $tools = ['ffmpeg','ffprobe','ffplay'];

    public static function init(){
        if(!self::path()){
            echo "A package requires ffmpeg to be installed, do you want to install it?\n";
            if(user_input::yesNo()){
                self::install();
            }
            return;
        }

        if(!self::isRegistered()){
            if(PHP_OS_FAMILY === 'Windows'){
                echo "A package requires ffmpeg, it is installed but not on user PATH, would you like to add it?\n";
            }
            else{
                echo "A package requires ffmpeg, it is installed but not on PATH, would you like to link it into /usr/local/bin?\n";
            }
            if(user_input::yesNo()){
                self::register();
            }
        }
    }

    /**
     * Checks whether a bare ffmpeg command works.
     *
     * @return boolean Whether ffmpeg is on PATH.
     */
    public static function isRegistered():bool{
        return cmd::which('ffmpeg') !== null;
    }

    /**
     * Finds an ffmpeg executable.
     *
     * @param string $exe ffmpeg, ffprobe or ffplay.
     * @return string|null The full path, or null if it is not installed.
     */
    public static function path(string $exe="ffmpeg"):?string{
        $exe = strtolower($exe);
        if(!in_array($exe, self::$tools, true)){
            return null;
        }

        if(PHP_OS_FAMILY === 'Windows'){
            $base = str_replace('\\', '/', self::baseDir());
            $hits = glob("$base/*/bin/$exe.exe");

            if(is_array($hits) && !empty($hits)){
                // Highest version first.  $b,$a (not $a,$b) makes it descending.
                usort($hits, fn($a, $b) => version_compare(self::verOf($b), self::verOf($a)));
                return str_replace('/', '\\', $hits[0]);
            }

            // Installed some other way (winget, scoop, choco...) and on PATH.
            return cmd::which($exe);
        }

        // Linux: apt puts these in /usr/bin.
        if($found = cmd::which($exe)){
            return $found;
        }
        foreach(['/usr/bin','/usr/local/bin','/snap/bin'] as $dir){
            if(is_file("$dir/$exe") && is_executable("$dir/$exe")){
                return "$dir/$exe";
            }
        }
        return null;
    }

    /**
     * Gets the installed version.
     *
     * @param string $exe ffmpeg, ffprobe or ffplay.
     * @return string|null For this package's own Windows install, the build folder name (e.g. ffmpeg-8.1.1-full_build),
     *                     otherwise the version the binary reports (e.g. 6.1.1-3ubuntu5). Null if not installed.
     */
    public static function version(string $exe="ffmpeg"):?string{
        $path = self::path($exe);
        if(!$path){
            return null;
        }

        if(PHP_OS_FAMILY === 'Windows' && self::isOwnInstall($path)){
            return basename(dirname(dirname($path)));
        }

        // First line looks like "ffmpeg version 6.1.1-3ubuntu5 Copyright (c) ..."
        exec(escapeshellarg($path) . ' -version 2>&1', $out, $code);
        if($code === 0 && preg_match('/version\s+(\S+)/', $out[0] ?? '', $m)){
            return $m[1];
        }
        return null;
    }

    public static function install():bool{
        if(self::path()){
            mklog(1, "ffmpeg already installed (" . self::version() . ")");
            return self::register();
        }

        if(!(PHP_OS_FAMILY === 'Windows' ? self::installWindows() : self::installLinux())){
            return false;
        }

        mklog(1, "ffmpeg installed (" . self::version() . ")");
        return self::register();
    }

    /**
     * Makes the ffmpeg, ffprobe and ffplay commands work, does nothing for any that already do.
     *
     * @return boolean Whether they are all on PATH now.
     */
    public static function register():bool{
        if(!self::path()){
            mklog(3, "Cannot register ffmpeg because it is not installed");
            return false;
        }
        if(self::isRegistered()){
            return true;
        }

        // On Windows the first call adds the bin folder, so the other two are found already there.
        $ok = true;
        foreach(self::$tools as $tool){
            if($path = self::path($tool)){
                $ok = cmd::addToPath($path) && $ok;
            }
        }

        if($ok){
            mklog(1, "Registered ffmpeg on PATH");
        }
        return $ok;
    }

    //Windows
    private static function installWindows():bool{
        $sevenZip = self::sevenZip();
        if(!$sevenZip){
            mklog(3, "7zip is needed to extract the ffmpeg download but it is not installed");
            return false;
        }

        $base = self::baseDir();
        if(!files::ensureFolder($base)){
            mklog(3, "Failed to ensure base install directory");
            return false;
        }

        // Download to temp — the filename doesn't matter, we read the version from the folder later.
        $tmp = 'temp\\e_ffmpeg';
        if(!files::ensureFolder($tmp)){
            mklog(3, "Failed to ensure temporary download directory");
            return false;
        }
        $archive = $tmp . '\\ffmpeg-latest-' . time() . '.7z';

        if(!downloader::downloadFile(self::$url, $archive)){
            @unlink($archive);
            return false;
        }

        // error page downloaded
        if(filesize($archive) < 10000000){
            mklog(3, "ffmpeg download too small, likely failed");
            @unlink($archive);
            return false;
        }

        echo "Extracting ffmpeg build using 7zip...\n";
        // Extract into the base; the archive holds one top folder (ffmpeg-<ver>-full_build\)
        // so it lands as ...\ffmpeg\ffmpeg-<ver>-full_build\bin\ffmpeg.exe automatically.
        exec(escapeshellarg($sevenZip) . ' x ' . escapeshellarg($archive) . ' -o' . escapeshellarg($base) . ' -y', $out, $code);
        @unlink($archive);

        if($code > 1){   // 0 = ok, 1 = warning, 2+ = real error
            mklog(3, "7z extraction failed (code $code):\n" . implode("\n", $out));
            return false;
        }

        if(!self::path()){
            mklog(3, "ffmpeg.exe not found after extraction");
            return false;
        }
        return true;
    }

    /**
     * Finds 7z.exe, offering to install it through the e_7zip package when that is available.
     */
    private static function sevenZip():?string{
        if(!class_exists('e_7zip')){
            return cmd::which('7z');
        }

        if(!e_7zip::path()){
            echo "ffmpeg needs 7zip to extract its download, do you want to install it?\n";
            if(!user_input::yesNo() || !e_7zip::install()){
                return null;
            }
        }
        return e_7zip::path();
    }

    private static function isOwnInstall(string $path):bool{
        $base = strtolower(rtrim(str_replace('/', '\\', self::baseDir()), '\\')) . '\\';
        return str_starts_with(strtolower(str_replace('/', '\\', $path)), $base);
    }

    // ...\ffmpeg-8.1.1-full_build\bin\ffmpeg.exe  ->  "8.1.1"
    private static function verOf(string $exePath):string{
        $folder = basename(dirname(dirname($exePath)));        // ffmpeg-8.1.1-full_build
        return preg_match('/(\d+(?:\.\d+)*)/', $folder, $m) ? $m[1] : '0';
    }
    private static function baseDir(): string {
        return getenv('LOCALAPPDATA') . '\\Programs\\ffmpeg';
    }

    //Linux
    private static function installLinux():bool{
        if(!cmd::which('apt-get')){
            mklog(3, "Automatic ffmpeg install needs apt (Ubuntu/Debian), please install ffmpeg with your package manager");
            return false;
        }
        if(!is_admin::check()){
            mklog(1, "Installing ffmpeg needs root, you may be asked for your sudo password");
        }

        echo "Installing ffmpeg with apt, this can take a few minutes...\n";
        if(!linuxcmd::aptInstall('ffmpeg') || !self::path()){
            mklog(3, "Failed to install ffmpeg with apt");
            return false;
        }
        return true;
    }
}
