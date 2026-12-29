# LetsMarkNow launcher for Windows (PowerShell 5.1+).
#
# Starts the browser in the dedicated LetsMarkNow profile and loads the
# unpacked extension through Chrome's DevTools Protocol
# (Extensions.loadUnpacked). Chrome 137+ ignores --load-extension in
# branded Chrome and the DisableLoadExtensionCommandLineSwitch restore
# flag is gone/ineffective by Chrome 146, so the extension is loaded
# with --enable-unsafe-extension-debugging instead.
#
# Transport note: the DevTools protocol only exposes
# Extensions.loadUnpacked to clients connected with
# --remote-debugging-pipe. On Windows that means two inherited
# anonymous-pipe handles passed as --remote-debugging-io-pipes=<in>,<out>
# (NUL-terminated JSON), which the small C# helper below sets up via
# CreateProcess. We also pass --remote-debugging-port=0 so an
# already-running dedicated profile can be reached over the DevTools
# WebSocket (DevToolsActivePort file) on the next shortcut click.
#
# This script stays resident (hidden window) while the browser runs:
# closing the pipe would make Chrome exit. It logs to launch.log.
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$BrowserExe,
    [string]$BrowserName = "chrome",
    [Parameter(Mandatory = $true)][string]$ExtensionDir,
    [Parameter(Mandatory = $true)][string]$ProfileDir,
    [string]$StartUrl = "chrome://newtab",
    [Parameter(Mandatory = $true)][string]$LogFile
)

$ErrorActionPreference = "Continue"

function Write-Log {
    param([string]$Message)
    $line = "{0} {1}" -f (Get-Date -Format "yyyy-MM-dd HH:mm:ss"), $Message
    try {
        $dir = Split-Path $LogFile -Parent
        if (-not (Test-Path $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
        Add-Content -Path $LogFile -Value $line -Encoding ASCII
    } catch { }
    Write-Host $line
}

function Send-CdpWs {
    param($Socket, [string]$Json)
    $bytes = [Text.Encoding]::UTF8.GetBytes($Json)
    $segment = New-Object System.ArraySegment[byte] -ArgumentList (, $bytes)
    $Socket.SendAsync($segment, [System.Net.WebSockets.WebSocketMessageType]::Text,
        $true, [Threading.CancellationToken]::None).GetAwaiter().GetResult() | Out-Null
}

function Receive-CdpWs {
    param($Socket)
    $buffer = New-Object byte[] 65536
    $stream = New-Object IO.MemoryStream
    do {
        $segment = New-Object System.ArraySegment[byte] -ArgumentList (, $buffer)
        $result = $Socket.ReceiveAsync($segment,
            [Threading.CancellationToken]::None).GetAwaiter().GetResult()
        $stream.Write($buffer, 0, $result.Count)
    } while (-not $result.EndOfMessage)
    return [Text.Encoding]::UTF8.GetString($stream.ToArray())
}

function Invoke-CdpWs {
    param($Socket, [int]$Id, [string]$Method, [hashtable]$Params)
    $payload = @{ id = $Id; method = $Method; params = $Params } | ConvertTo-Json -Compress
    Send-CdpWs $Socket $payload
    while ($true) {
        $message = Receive-CdpWs $Socket | ConvertFrom-Json
        if ($message.id -eq $Id) {
            if ($message.error) {
                throw "$Method failed: $($message.error | ConvertTo-Json -Compress)"
            }
            return $message.result
        }
    }
}

function Try-ExistingInstance {
    $pidFile = Join-Path (Split-Path $ProfileDir -Parent) "launch.pid"
    $running = $false
    if (Test-Path $pidFile) {
        try {
            $oldPid = [int](Get-Content $pidFile -Raw).Trim()
            if (Get-Process -Id $oldPid -ErrorAction SilentlyContinue) { $running = $true }
        } catch { }
    }
    $portFile = Join-Path $ProfileDir "DevToolsActivePort"
    if (Test-Path $portFile) {
        try {
            $lines = @(Get-Content $portFile | Where-Object { $_.Trim() })
            $port = [int]$lines[0]
            $version = Invoke-RestMethod -Uri "http://127.0.0.1:$port/json/version" -TimeoutSec 2
            $wsUrl = $version.webSocketDebuggerUrl
            if (-not $wsUrl) { $wsUrl = "ws://127.0.0.1:$port$($lines[1])" }
            Write-Log "Existing instance on port ${port}: $($version.Browser)"
            $socket = New-Object System.Net.WebSockets.ClientWebSocket
            $socket.ConnectAsync([Uri]$wsUrl,
                [Threading.CancellationToken]::None).GetAwaiter().GetResult() | Out-Null
            try {
                try {
                    $result = Invoke-CdpWs $socket 1 "Extensions.loadUnpacked" `
                        @{ path = $ExtensionDir }
                    Write-Log "Extensions.loadUnpacked (websocket) id=$($result.id)"
                } catch {
                    Write-Log "loadUnpacked over websocket failed ($($_.Exception.Message)); extension should already be loaded in this profile"
                }
                Invoke-CdpWs $socket 2 "Target.createTarget" @{ url = $StartUrl } | Out-Null
                Write-Log "Opened $StartUrl in existing instance"
            } finally {
                try {
                    $socket.CloseAsync([System.Net.WebSockets.WebSocketCloseStatus]::NormalClosure,
                        "", [Threading.CancellationToken]::None).GetAwaiter().GetResult() | Out-Null
                } catch { }
                $socket.Dispose()
            }
            return $true
        } catch {
            Write-Log "Existing-instance check failed: $($_.Exception.Message)"
            if (-not $running) {
                Write-Log "Stale DevToolsActivePort; launching fresh"
                return $false
            }
        }
    }
    if ($running) {
        Start-Process -FilePath $BrowserExe `
            -ArgumentList "--user-data-dir=`"$ProfileDir`" $StartUrl"
        Write-Log "Forwarded $StartUrl to running profile"
        return $true
    }
    return $false
}

# C# helper: CreateProcess with inherited anonymous pipes for the
# DevTools pipe transport, NUL-terminated JSON, loadUnpacked, open tab,
# then wait for the browser to exit. Returns log lines joined by \n.
$helperSource = @'
using System;
using System.IO;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading.Tasks;

public static class LetsMarkNowPipeLauncher
{
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    struct STARTUPINFO
    {
        public int cb;
        public string lpReserved;
        public string lpDesktop;
        public string lpTitle;
        public int dwX, dwY, dwXSize, dwYSize;
        public int dwXCountChars, dwYCountChars, dwFillAttribute, dwFlags;
        public short wShowWindow, cbReserved2;
        public IntPtr lpReserved2, hStdInput, hStdOutput, hStdError;
    }

    [StructLayout(LayoutKind.Sequential)]
    struct PROCESS_INFORMATION
    {
        public IntPtr hProcess, hThread;
        public int dwProcessId, dwThreadId;
    }

    [StructLayout(LayoutKind.Sequential)]
    struct SECURITY_ATTRIBUTES
    {
        public int nLength;
        public IntPtr lpSecurityDescriptor;
        public bool bInheritHandle;
    }

    [DllImport("kernel32.dll", SetLastError = true)]
    static extern bool CreatePipe(out IntPtr hReadPipe, out IntPtr hWritePipe,
        ref SECURITY_ATTRIBUTES lpPipeAttributes, int nSize);

    [DllImport("kernel32.dll", SetLastError = true)]
    static extern bool SetHandleInformation(IntPtr hObject, int dwMask, int dwFlags);

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    static extern bool CreateProcess(string lpApplicationName, StringBuilder lpCommandLine,
        IntPtr lpProcessAttributes, IntPtr lpThreadAttributes, bool bInheritHandles,
        int dwCreationFlags, IntPtr lpEnvironment, string lpCurrentDirectory,
        ref STARTUPINFO lpStartupInfo, out PROCESS_INFORMATION lpProcessInformation);

    [DllImport("kernel32.dll", SetLastError = true)]
    static extern bool CloseHandle(IntPtr hObject);

    [DllImport("kernel32.dll", SetLastError = true)]
    static extern int WaitForSingleObject(IntPtr hHandle, int dwMilliseconds);

    const int HANDLE_FLAG_INHERIT = 1;

    static string Quote(string value)
    {
        return "\"" + value.Replace("\"", "\\\"") + "\"";
    }

    static void Send(FileStream stream, string json)
    {
        byte[] bytes = Encoding.UTF8.GetBytes(json + "\0");
        stream.Write(bytes, 0, bytes.Length);
        stream.Flush();
    }

    static string ReadMessage(FileStream stream, MemoryStream buffer, int timeoutMs)
    {
        byte[] chunk = new byte[65536];
        while (true)
        {
            byte[] data = buffer.ToArray();
            int nul = Array.IndexOf(data, (byte)0);
            if (nul >= 0)
            {
                string message = Encoding.UTF8.GetString(data, 0, nul);
                buffer.SetLength(0);
                if (nul + 1 < data.Length)
                    buffer.Write(data, nul + 1, data.Length - nul - 1);
                return message;
            }
            Task<int> read = stream.ReadAsync(chunk, 0, chunk.Length);
            if (!read.Wait(timeoutMs))
                throw new TimeoutException("timed out waiting for browser reply");
            int count = read.Result;
            if (count == 0)
                throw new EndOfStreamException("browser closed the DevTools pipe");
            buffer.Write(chunk, 0, count);
        }
    }

    static string Call(FileStream write, FileStream read, MemoryStream buffer,
        int id, string method, string paramsJson, StringBuilder log)
    {
        Send(write, "{\"id\":" + id + ",\"method\":\"" + method +
            "\",\"params\":" + paramsJson + "}");
        while (true)
        {
            string message = ReadMessage(read, buffer, 20000);
            if (message.Contains("\"id\":" + id) || message.Contains("\"id\": " + id))
            {
                if (message.Contains("\"error\""))
                    throw new Exception(method + " failed: " + message);
                return message;
            }
        }
    }

    static string JsonEscape(string value)
    {
        return value.Replace("\\", "\\\\").Replace("\"", "\\\"");
    }

    public static string Launch(string exe, string extensionDir, string profileDir,
        string startUrl)
    {
        StringBuilder log = new StringBuilder();
        SECURITY_ATTRIBUTES inheritable = new SECURITY_ATTRIBUTES();
        inheritable.nLength = Marshal.SizeOf(typeof(SECURITY_ATTRIBUTES));
        inheritable.bInheritHandle = true;

        IntPtr cmdRead, cmdWrite, repRead, repWrite;
        if (!CreatePipe(out cmdRead, out cmdWrite, ref inheritable, 0))
            throw new Exception("CreatePipe (commands) failed: " + Marshal.GetLastWin32Error());
        if (!CreatePipe(out repRead, out repWrite, ref inheritable, 0))
            throw new Exception("CreatePipe (replies) failed: " + Marshal.GetLastWin32Error());
        // Parent ends must not be inherited by the browser.
        SetHandleInformation(cmdWrite, HANDLE_FLAG_INHERIT, 0);
        SetHandleInformation(repRead, HANDLE_FLAG_INHERIT, 0);

        string args =
            "--enable-unsafe-extension-debugging " +
            "--remote-debugging-pipe " +
            "--remote-debugging-io-pipes=" + cmdRead.ToInt64() + "," + repWrite.ToInt64() + " " +
            "--remote-debugging-port=0 " +
            "--disable-features=DisableLoadExtensionCommandLineSwitch " +
            "--load-extension=" + Quote(extensionDir) + " " +
            "--user-data-dir=" + Quote(profileDir) + " " +
            "--no-first-run --no-default-browser-check about:blank";
        log.AppendLine("Launching: " + Quote(exe) + " " + args);

        STARTUPINFO startup = new STARTUPINFO();
        startup.cb = Marshal.SizeOf(typeof(STARTUPINFO));
        PROCESS_INFORMATION process;
        StringBuilder commandLine = new StringBuilder(Quote(exe) + " " + args);
        bool ok = CreateProcess(exe, commandLine, IntPtr.Zero, IntPtr.Zero, true,
            0, IntPtr.Zero, null, ref startup, out process);
        CloseHandle(cmdRead);
        CloseHandle(repWrite);
        if (!ok)
            throw new Exception("CreateProcess failed: " + Marshal.GetLastWin32Error());
        CloseHandle(process.hThread);

        try
        {
            using (FileStream write = new FileStream(
                       new Microsoft.Win32.SafeHandles.SafeFileHandle(cmdWrite, true),
                       FileAccess.Write))
            using (FileStream read = new FileStream(
                       new Microsoft.Win32.SafeHandles.SafeFileHandle(repRead, true),
                       FileAccess.Read))
            {
                MemoryStream buffer = new MemoryStream();
                try
                {
                    string result = Call(write, read, buffer, 1,
                        "Extensions.loadUnpacked",
                        "{\"path\":\"" + JsonEscape(extensionDir) + "\"}", log);
                    log.AppendLine("Extensions.loadUnpacked (pipe) reply: " + result);
                    Call(write, read, buffer, 2, "Target.createTarget",
                        "{\"url\":\"" + JsonEscape(startUrl) + "\"}", log);
                    log.AppendLine("Opened " + startUrl);
                }
                catch (Exception ex)
                {
                    log.AppendLine("ERROR loading extension: " + ex.Message);
                    log.AppendLine("Fallback: the browser window is open; if the " +
                        "extension is missing, send this log file to support.");
                    try
                    {
                        Call(write, read, buffer, 3, "Target.createTarget",
                            "{\"url\":\"" + JsonEscape(startUrl) + "\"}", log);
                    }
                    catch { }
                }
                // Drain events until the browser exits so the pipe never fills.
                byte[] chunk = new byte[65536];
                while (WaitForSingleObject(process.hProcess, 500) == 258)
                {
                    Task<int> pending = read.ReadAsync(chunk, 0, chunk.Length);
                    if (pending.Wait(500) && pending.Result == 0)
                        break;
                }
            }
        }
        finally
        {
            WaitForSingleObject(process.hProcess, -1);
            CloseHandle(process.hProcess);
        }
        log.AppendLine("Browser exited");
        return log.ToString();
    }
}
'@

Write-Log "LetsMarkNow launcher (CDP) browser=$BrowserName exe=$BrowserExe"
if (Try-ExistingInstance) { exit 0 }

$baseDir = Split-Path $ProfileDir -Parent
if (-not (Test-Path $ProfileDir)) { New-Item -ItemType Directory -Path $ProfileDir -Force | Out-Null }
$pidFile = Join-Path $baseDir "launch.pid"
Set-Content -Path $pidFile -Value $PID -Encoding ASCII
try {
    Add-Type -TypeDefinition $helperSource -Language CSharp
    $result = [LetsMarkNowPipeLauncher]::Launch($BrowserExe, $ExtensionDir, $ProfileDir, $StartUrl)
    foreach ($line in ($result -split "`r?`n")) {
        if ($line.Trim()) { Write-Log $line.Trim() }
    }
} catch {
    Write-Log "ERROR launching browser: $($_.Exception.Message)"
    Write-Log "Fallback: opening browser without CDP load"
    Start-Process -FilePath $BrowserExe -ArgumentList `
        "--disable-features=DisableLoadExtensionCommandLineSwitch --load-extension=`"$ExtensionDir`" --user-data-dir=`"$ProfileDir`" --no-first-run --no-default-browser-check $StartUrl"
} finally {
    try {
        if ((Get-Content $pidFile -Raw).Trim() -eq "$PID") { Remove-Item $pidFile -Force }
    } catch { }
}
