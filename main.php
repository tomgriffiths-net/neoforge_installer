<?php
/**
 * Installs NeoForge servers, with the list of NeoForge versions read from NeoForge's Maven repository.
 *
 * NeoForge versions say which Minecraft version they are for:
 * - Minecraft 1.20.2 to 1.21.11: 20.2.N, 21.0.N (Minecraft 1.21), 21.1.N ... 21.11.N, some ending in -beta.
 * - Minecraft 26.1 and newer: year.drop.hotfix.build, 26.1.0.N is Minecraft 26.1 and 26.1.2.N is Minecraft 26.1.2.
 * - Minecraft 1.20.1: 47.1.N, published as net.neoforged:forge 1.20.1-47.1.N, installed like Forge.
 * Alphas for snapshots and April fools versions aren't listed.
 */
class neoforge_installer{
    private const FAILED_LIST_RETRY_SECONDS = 300;

    private static $fetched = []; // url => ['time' => when it was read, 'body' => string or null, 'failed' => bool]
    private static $lastError = "";

    public static function init():void{
        $defaultSettings = array(
            "url" => "https://maven.neoforged.net/releases/net/neoforged",
            "libraryDir" => "mcservers/library/neoforge",
            "listCacheMinutes" => 60
        );
        foreach($defaultSettings as $settingName => $settingValue){
            settings::set($settingName, $settingValue, false);
        }
    }
    public static function setSetting(string $settingName, mixed $settingValue, bool $overwrite):bool{
        return settings::set($settingName, $settingValue, $overwrite);
    }
    /**
     * Why the last downloadVersion() or installNeoForge() failed, "" if it didn't.
     */
    public static function lastError():string{
        return self::$lastError;
    }
    /**
     * Lists every NeoForge version servers can be made with.
     *
     * @param boolean $refresh Read the lists from NeoForge's Maven repository again, even if they were read recently.
     * @return array Minecraft version => NeoForge versions, both newest first. Empty if the lists can't be read and none were saved before.
     */
    public static function listVersions(bool $refresh=false):array{
        $versions = [];
        foreach(self::mavenVersions("neoforge", $refresh) as $version){
            $minecraftVersion = self::minecraftVersionOf($version);
            if($minecraftVersion !== null && $minecraftVersion !== "1.20.1"){
                $versions[$minecraftVersion][] = $version;
            }
        }
        foreach(self::mavenVersions("forge", $refresh) as $version){
            if(preg_match('/^1\.20\.1-(47\.1\.\d+)$/', $version, $match) === 1){
                $versions["1.20.1"][] = $match[1];
            }
        }

        foreach($versions as $minecraftVersion => $builds){
            $builds = array_values(array_unique($builds));
            usort($builds, fn($a, $b) => version_compare($b, $a));
            $versions[$minecraftVersion] = $builds;
        }
        uksort($versions, fn($a, $b) => version_compare((string) $b, (string) $a));

        return $versions;
    }
    /**
     * Lists the NeoForge versions of a channel.
     *
     * @param string $channel "stable" for versions that aren't betas, "beta" for all of them.
     * @return array Minecraft version => NeoForge versions, both newest first, only Minecraft versions that have any.
     */
    public static function listChannelVersions(string $channel="stable"):array{
        $versions = self::listVersions();
        if(strtolower($channel) === "beta"){
            return $versions;
        }
        foreach($versions as $minecraftVersion => $builds){
            $builds = array_values(array_filter($builds, fn($build) => !self::isBeta($build)));
            if($builds === []){
                unset($versions[$minecraftVersion]);
            }
            else{
                $versions[$minecraftVersion] = $builds;
            }
        }
        return $versions;
    }
    /**
     * @param string $channel "stable" or "beta", see listChannelVersions().
     * @return array The Minecraft versions NeoForge has versions for in the channel, newest first.
     */
    public static function listMinecraftVersions(string $channel="beta"):array{
        return array_map('strval', array_keys(self::listChannelVersions($channel)));
    }
    /**
     * @param string $channel "stable" or "beta", see listChannelVersions().
     * @return array The NeoForge versions for a Minecraft version in the channel, newest first.
     */
    public static function listSpecialVersions(string $minecraftVersion, string $channel="beta"):array{
        return self::listChannelVersions($channel)[$minecraftVersion] ?? [];
    }
    /**
     * The newest Minecraft version with a NeoForge version in the channel.
     */
    public static function latestMinecraftVersion(string $channel="stable"):?string{
        $first = array_key_first(self::listChannelVersions($channel));
        return $first === null ? null : (string) $first;
    }
    /**
     * The NeoForge version to use for a Minecraft version: the newest in the channel.
     */
    public static function defaultBuild(string $minecraftVersion, string $channel="stable"):?string{
        return self::listSpecialVersions($minecraftVersion, $channel)[0] ?? null;
    }
    /**
     * Whether a NeoForge version is a beta, e.g. 26.3.0.5-beta.
     */
    public static function isBeta(string $version):bool{
        return str_ends_with($version, "-beta");
    }
    /**
     * Works out which Minecraft version a NeoForge version is for.
     *
     * @param string $version A NeoForge version, e.g. 21.1.77, 21.0.0-beta, 26.1.2.130 or 47.1.106.
     * @return string|null The Minecraft version, e.g. 1.21.1, 1.21, 26.1.2 or 1.20.1, or null if it isn't a NeoForge version that is listed.
     */
    public static function minecraftVersionOf(string $version):?string{
        if(preg_match('/^47\.1\.\d+$/', $version) === 1){
            return "1.20.1";
        }
        if(preg_match('/^(2[0-5])\.(\d+)\.\d+(?:-beta)?$/', $version, $match) === 1){
            return "1." . $match[1] . ($match[2] === "0" ? "" : "." . $match[2]);
        }
        if(preg_match('/^(\d{2})\.(\d+)\.(\d+)\.\d+(?:-beta)?$/', $version, $match) === 1 && (int) $match[1] >= 26){
            return $match[1] . "." . $match[2] . ($match[3] === "0" ? "" : "." . $match[3]);
        }
        return null;
    }
    /**
     * The file a NeoForge server starts from once it is installed, relative to the server's folder: its JVM arguments file for this OS.
     */
    public static function argsFile(string $minecraftVersion, string $version):string{
        $file = (PHP_OS_FAMILY === 'Windows' ? "win" : "unix") . "_args.txt";
        if($minecraftVersion === "1.20.1"){
            return "libraries/net/neoforged/forge/1.20.1-" . $version . "/" . $file;
        }
        return "libraries/net/neoforged/neoforge/" . $version . "/" . $file;
    }
    /**
     * Downloads a NeoForge installer to the library folder, checking it against the SHA-1 NeoForge publishes for it.
     *
     * @return boolean Whether the installer is in the library folder.
     */
    public static function downloadVersion(string $minecraftVersion, string $version):bool{
        self::$lastError = "";
        if(!self::validVersion($minecraftVersion, $version)){
            self::fail("NeoForge " . $version . " isn't a NeoForge version for Minecraft " . $minecraftVersion);
            return false;
        }
        $file = self::libraryFile($minecraftVersion, $version);
        if(is_file($file)){
            return true;
        }

        $url = self::installerUrl($minecraftVersion, $version);
        $download = $file . ".download";
        @unlink($download);
        if(!downloader::downloadFile($url, $download)){
            self::fail("Failed to download the NeoForge " . $version . " installer from " . $url);
            return false;
        }

        $start = (string) @file_get_contents($download, false, null, 0, 2);
        if($start !== "PK"){
            @unlink($download);
            self::fail("What was downloaded from " . $url . " isn't a jar file");
            return false;
        }
        $sha1 = self::fetch($url . ".sha1");
        if(is_string($sha1) && preg_match('/^\s*([0-9a-f]{40})/i', $sha1, $match) === 1){
            if(strtolower($match[1]) !== sha1_file($download)){
                @unlink($download);
                self::fail("The NeoForge " . $version . " installer downloaded from " . $url . " is damaged (its SHA-1 doesn't match)");
                return false;
            }
        }
        else{
            mklog(2, "Couldn't get the SHA-1 of the NeoForge " . $version . " installer to check it, using it anyway");
        }

        if(!@rename($download, $file)){
            @unlink($download);
            self::fail("Failed to save the NeoForge " . $version . " installer to " . $file);
            return false;
        }
        return true;
    }
    /**
     * Installs a NeoForge server into a folder, or another NeoForge version into a server's folder to update it: the new version's
     * libraries are added next to the old ones and nothing else in the folder is touched.
     * The installer's output is saved to installer.log in the folder.
     *
     * @param string $minecraftVersion The Minecraft version, e.g. 1.21.1.
     * @param string $version The NeoForge version, e.g. 21.1.77.
     * @param string $path The server's folder, made if it doesn't exist.
     * @param boolean $autoDownload Download the installer, and install the Java it needs, if they aren't there already.
     * @return boolean Whether the installer finished and the server's arguments file for that version is there.
     */
    public static function installNeoForge(string $minecraftVersion, string $version, string $path, bool $autoDownload=true):bool{
        self::$lastError = "";
        if(!self::validVersion($minecraftVersion, $version)){
            self::fail("NeoForge " . $version . " isn't a NeoForge version for Minecraft " . $minecraftVersion);
            return false;
        }

        $java = self::javaExecutable($minecraftVersion, $autoDownload);
        if($java === null){
            return false;
        }

        $library = self::libraryFile($minecraftVersion, $version);
        if(!is_file($library) && (!$autoDownload || !self::downloadVersion($minecraftVersion, $version))){
            if(self::$lastError === ""){
                self::fail("The NeoForge " . $version . " installer isn't in " . dirname($library));
            }
            return false;
        }

        if(!is_dir($path) && !files::mkFolder($path)){
            self::fail("Failed to make " . $path);
            return false;
        }

        $name = basename($library);
        $installer = $path . DIRECTORY_SEPARATOR . $name;
        if(!files::copyFile($library, $installer)){
            self::fail("Failed to copy the NeoForge installer to " . $path);
            return false;
        }

        $log = $path . DIRECTORY_SEPARATOR . "installer.log";
        mklog(1, "Installing NeoForge " . $version . " in " . $path);
        $exit = self::runLogged([$java, "-jar", $installer, "--installServer", $path], $path, $log);

        @unlink($installer);
        // The installer writes its own log next to where it is run from too.
        @unlink($installer . ".log");

        $argsFile = $path . DIRECTORY_SEPARATOR . self::argsFile($minecraftVersion, $version);
        if($exit !== 0 || !is_file($argsFile)){
            self::fail("Installing NeoForge " . $version . " failed (" . ($exit === 0 ? "the installer finished, but " . self::argsFile($minecraftVersion, $version) . " isn't there" : ($exit === -1 ? "Java couldn't be started" : "the installer exited with " . $exit)) . "), see " . $log);
            mklog(2, "The end of " . $log . self::lastLines($log));
            return false;
        }
        return true;
    }
    /**
     * Gets the oldest Java a Minecraft version's NeoForge server runs on, from the javaRules in files/versions.json.
     *
     * @return integer|null The major Java version, or null if NeoForge isn't made for that version.
     */
    public static function minimumJavaVersion(string $minecraftVersion):?int{
        if(preg_match('/^(1|\d{2})\.\d+(?:\.\d+)?$/', $minecraftVersion) !== 1){
            return null;
        }
        foreach(self::config()['javaRules'] ?? [] as $rule){
            if(version_compare($minecraftVersion, $rule['from'], '>=') && ($rule['to'] === null || version_compare($minecraftVersion, $rule['to'], '<='))){
                return (int) $rule['java'];
            }
        }
        return null;
    }
    /**
     * Finds a Java new enough for a Minecraft version's NeoForge server, installing one through e_java if needed.
     *
     * @return string|null The java executable, or null if none is installed.
     */
    public static function javaExecutable(string $minecraftVersion, bool $autoInstall=true):?string{
        $minimum = self::minimumJavaVersion($minecraftVersion);
        if($minimum === null){
            self::fail("Cannot find Java for NeoForge " . $minecraftVersion . ": files/versions.json has no javaRules entry for it");
            return null;
        }

        $java = e_java::path($minimum, true);
        if($java === null && $autoInstall){
            $install = $minimum;
            foreach(self::config()['ltsJava'] ?? [] as $lts){
                if($lts >= $minimum){
                    $install = $lts;
                    break;
                }
            }
            mklog(1, "NeoForge for Minecraft " . $minecraftVersion . " needs Java " . $minimum . " or newer, installing Java " . $install);
            if(e_java::install($install)){
                $java = e_java::path($minimum, true);
            }
        }
        if($java === null){
            self::fail("NeoForge for Minecraft " . $minecraftVersion . " needs Java " . $minimum . " or newer, which is not installed");
        }
        return $java;
    }
    /**
     * Whether a NeoForge version is one for that Minecraft version, and safe to put in file names and commands.
     */
    private static function validVersion(string $minecraftVersion, string $version):bool{
        return preg_match('/^[0-9][0-9.]*(?:-beta)?$/', $version) === 1 && self::minecraftVersionOf($version) === $minecraftVersion;
    }
    /**
     * Logs why something failed, and keeps it for lastError().
     */
    private static function fail(string $error):void{
        self::$lastError = $error;
        mklog(2, $error);
    }
    private static function installerUrl(string $minecraftVersion, string $version):string{
        $base = rtrim((string) settings::read("url"), "/");
        if($minecraftVersion === "1.20.1"){
            return $base . "/forge/1.20.1-" . $version . "/forge-1.20.1-" . $version . "-installer.jar";
        }
        return $base . "/neoforge/" . $version . "/neoforge-" . $version . "-installer.jar";
    }
    private static function libraryFile(string $minecraftVersion, string $version):string{
        return rtrim((string) settings::read("libraryDir"), "/\\") . DIRECTORY_SEPARATOR . basename(self::installerUrl($minecraftVersion, $version));
    }
    /**
     * The versions in an artifact's maven-metadata.xml, read again after listCacheMinutes, and saved in the library folder for when
     * NeoForge's Maven repository can't be reached.
     */
    private static function mavenVersions(string $artifact, bool $refresh):array{
        $url = rtrim((string) settings::read("url"), "/") . "/" . $artifact . "/maven-metadata.xml";
        $cacheFile = rtrim((string) settings::read("libraryDir"), "/\\") . DIRECTORY_SEPARATOR . $artifact . "-maven-metadata.xml";
        $minutes = settings::read("listCacheMinutes");
        $seconds = (is_int($minutes) && $minutes >= 0 ? $minutes : 60) * 60;

        $known = self::$fetched[$url] ?? null;
        $fresh = is_array($known) && time() - $known['time'] < ($known['failed'] ? self::FAILED_LIST_RETRY_SECONDS : $seconds);
        if(!$fresh && !$refresh && is_file($cacheFile) && time() - (int) @filemtime($cacheFile) < $seconds){
            $body = @file_get_contents($cacheFile);
            if(is_string($body)){
                $known = self::$fetched[$url] = ['time' => (int) filemtime($cacheFile), 'body' => $body, 'failed' => false];
                $fresh = true;
            }
        }
        if(!$fresh || $refresh){
            $body = self::fetch($url);
            if(is_string($body) && str_contains($body, "<versioning>")){
                if(files::ensureFolder(dirname($cacheFile))){
                    @file_put_contents($cacheFile . ".tmp", $body);
                    if(!@rename($cacheFile . ".tmp", $cacheFile)){
                        @unlink($cacheFile . ".tmp");
                    }
                }
                $known = self::$fetched[$url] = ['time' => time(), 'body' => $body, 'failed' => false];
            }
            else{
                $saved = is_file($cacheFile) ? @file_get_contents($cacheFile) : false;
                mklog(2, "Failed to read the NeoForge versions from " . $url . (is_string($saved) ? ", using the list saved " . date("Y-m-d H:i", (int) filemtime($cacheFile)) : ""));
                $known = self::$fetched[$url] = ['time' => time(), 'body' => is_string($saved) ? $saved : null, 'failed' => true];
            }
        }

        if(!is_string($known['body'] ?? null)){
            return [];
        }
        preg_match_all('/<version>\s*([^<\s]+)\s*<\/version>/', $known['body'], $matches);
        return $matches[1];
    }
    /**
     * Reads a small file from the web.
     *
     * @return string|null Its contents, or null if it couldn't be read.
     */
    private static function fetch(string $url):?string{
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FAILONERROR => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => method_exists('downloader', 'userAgent') ? downloader::userAgent() : "PHP-CLI neoforge_installer"
        ]);
        $body = curl_exec($curl);
        if(!is_string($body)){
            mklog(0, "Failed to read " . $url . ": " . curl_error($curl));
            $body = null;
        }
        curl_close($curl);
        return $body;
    }
    /**
     * Runs a program with its output saved to a file.
     *
     * @return integer The program's exit code, or -1 if it couldn't be started.
     */
    private static function runLogged(array $command, string $cwd, string $log):int{
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
        if(!is_resource($process)){
            return -1;
        }
        return proc_close($process);
    }
    /**
     * The end of a log, for error messages.
     */
    private static function lastLines(string $log, int $count=5):string{
        $lines = @file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if(!is_array($lines) || $lines === []){
            return "";
        }
        return ":\n" . implode("\n", array_slice($lines, -$count));
    }
    /**
     * Reads files/versions.json: javaRules (which Java each range of Minecraft versions needs) and ltsJava (Java versions to install).
     */
    private static function config():array{
        $config = json::readFile(__DIR__ . '/files/versions.json', false);
        if(!is_array($config)){
            mklog(3, "Failed to read neoforge_installer's files/versions.json");
            return [];
        }
        return $config;
    }
}
