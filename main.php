<?php
/**
 * ffmpeg on Windows (gyan.dev's full build, per user), Ubuntu/Debian (apt) and Fedora (dnf). Fedora's own ffmpeg-free is built without
 * the H.264 and H.265 encoders (libx264, libx265), so on Fedora RPM Fusion's full ffmpeg is installed instead, see hasFullEncoders().
 */
class e_ffmpeg{
    private static $url = 'https://www.gyan.dev/ffmpeg/builds/ffmpeg-release-full.7z';
    private static $tools = ['ffmpeg','ffprobe','ffplay'];
    // CPU encoders a full build has and ffmpeg-free doesn't, which video_encoder uses.
    public const FULL_ENCODERS = ['libx264', 'libx265'];

    public static function init(){
        // Questions need someone at a terminal, unattended runs skip them.
        if(!sysenv::terminalInfo()['tty']){
            return;
        }

        if(!self::path()){
            echo "A package requires ffmpeg to be installed, do you want to install it?\n";
            if(user_input::yesNo()){
                self::install();
            }
            return;
        }

        // Fedora's own ffmpeg-free can't encode H.264 or H.265.
        if(PHP_OS_FAMILY !== 'Windows' && linuxcmd::packageManager() === 'dnf' && !self::hasFullEncoders()){
            echo "ffmpeg is installed without the H.264 and H.265 encoders (" . implode(", ", self::missingEncoders()) . " are missing, this is Fedora's ffmpeg-free),\n"
                . "would you like to switch to RPM Fusion's full ffmpeg? This adds the RPM Fusion free repository.\n";
            if(user_input::yesNo()){
                self::install();
            }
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
        exec(cmd::arg($path) . ' -version 2>&1', $out, $code);
        if($code === 0 && preg_match('/version\s+(\S+)/', $out[0] ?? '', $m)){
            return $m[1];
        }
        return null;
    }

    /**
     * The encoders of FULL_ENCODERS (or those given) that the installed ffmpeg doesn't have.
     *
     * @param array|null $encoders Encoder names as used with -c:v, FULL_ENCODERS if null.
     * @return array The missing ones, all of them if ffmpeg isn't installed.
     */
    public static function missingEncoders(?array $encoders=null):array{
        $encoders ??= self::FULL_ENCODERS;
        $path = self::path();
        if(!$path){
            return $encoders;
        }
        exec(cmd::arg($path) . ' -hide_banner -encoders 2>&1', $out, $code);
        $listed = [];
        foreach($out as $line){
            // " V....D libx264              libx264 H.264 / AVC ..."
            if(preg_match('/^\s*[VAS][.A-Z]{5}\s+(\S+)/', $line, $m) === 1){
                $listed[$m[1]] = true;
            }
        }
        return array_values(array_filter($encoders, fn($encoder) => !isset($listed[$encoder])));
    }
    /**
     * Whether the installed ffmpeg has the H.264 and H.265 encoders (libx264, libx265), which Fedora's ffmpeg-free doesn't.
     */
    public static function hasFullEncoders():bool{
        return self::missingEncoders() === [];
    }
    /**
     * Installs ffmpeg and makes its commands work. On Fedora an ffmpeg without the H.264 and H.265 encoders (ffmpeg-free)
     * is replaced by RPM Fusion's full ffmpeg, elsewhere an installed ffmpeg is left as it is.
     *
     * @return boolean Whether ffmpeg is installed (on Fedora: with the full encoders) and on PATH.
     */
    public static function install():bool{
        $fedora = PHP_OS_FAMILY !== 'Windows' && linuxcmd::packageManager() === 'dnf';
        if(self::path() && (!$fedora || self::hasFullEncoders())){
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
        // Checked before the 100MB+ download. 7zip's install question comes from e_7zip::init(), which runs first as a dependency.
        if(!class_exists('e_7zip') || !e_7zip::path()){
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
        $extracted = e_7zip::extract($archive, $base);
        @unlink($archive);

        if(!$extracted){
            return false;
        }

        if(!self::path()){
            mklog(3, "ffmpeg.exe not found after extraction");
            return false;
        }
        return true;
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
        $manager = linuxcmd::packageManager();
        if($manager === null){
            mklog(3, "Automatic ffmpeg install needs apt (Ubuntu/Debian) or dnf (Fedora), please install ffmpeg with your package manager");
            return false;
        }
        if(!is_admin::check()){
            mklog(1, "Installing ffmpeg needs root, you may be asked for your sudo password");
        }

        if($manager === 'apt'){
            echo "Installing ffmpeg with apt, this can take a few minutes...\n";
            if(!linuxcmd::install(['apt' => 'ffmpeg']) || !self::path()){
                mklog(3, "Failed to install ffmpeg with apt");
                return false;
            }
            return true;
        }
        return self::installFedora();
    }

    /**
     * Fedora: RPM Fusion's full ffmpeg, from its free repository (set up here if it isn't). Fedora's own ffmpeg-free is swapped for it,
     * as RPM Fusion says to, --allowerasing lets dnf replace ffmpeg-free's libraries that other programs share.
     */
    private static function installFedora():bool{
        if(!linuxcmd::isInstalled(['dnf' => 'rpmfusion-free-release'])){
            $release = (string) (sysenv::info()['major'] ?? '');
            if(preg_match('/^\d+$/', $release) !== 1){
                mklog(3, "Couldn't tell which Fedora release this is, to set up RPM Fusion");
                return false;
            }
            $url = "https://mirrors.rpmfusion.org/free/fedora/rpmfusion-free-release-$release.noarch.rpm";
            echo "Adding the RPM Fusion free repository (for the full ffmpeg)...\n";
            mklog(1, "Installing $url");
            if(linuxcmd::sudo('dnf install -y -q ' . cmd::arg($url)) !== 0 || !linuxcmd::isInstalled(['dnf' => 'rpmfusion-free-release'])){
                mklog(3, "Failed to add the RPM Fusion free repository");
                return false;
            }
        }

        echo "Installing RPM Fusion's ffmpeg, this can take a few minutes...\n";
        if(linuxcmd::isInstalled(['dnf' => 'ffmpeg-free'])){
            $code = linuxcmd::sudo('dnf swap -y -q ffmpeg-free ffmpeg --allowerasing');
        }
        else{
            $code = linuxcmd::sudo('dnf install -y -q --allowerasing ffmpeg');
        }
        if($code !== 0 || !self::path()){
            mklog(3, "Failed to install RPM Fusion's ffmpeg (dnf exit $code)");
            return false;
        }
        if(!self::hasFullEncoders()){
            mklog(3, "ffmpeg is installed but still without " . implode(", ", self::missingEncoders()) . ", run: sudo dnf swap ffmpeg-free ffmpeg --allowerasing");
            return false;
        }
        return true;
    }
}
