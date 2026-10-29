using System;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.IO;
using System.IO.Compression;
using System.Net.Sockets;
using System.Reflection;
using System.Text;
using System.Threading;
using System.Windows.Forms;

namespace WindowsAutomationHub
{
    static class Program
    {
        private const int Port = 49152;
        private static Process _phpProcess;
        private static NotifyIcon _trayIcon;
        private static string _runtimeDir;

        [STAThread]
        static void Main()
        {
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);

            bool createdNew;
            using (Mutex mutex = new Mutex(true, "Global\\WindowsAutomationHub_Launcher_Mutex", out createdNew))
            {
                if (!createdNew)
                {
                    // Already running: open or focus dashboard
                    LaunchEdge("http://127.0.0.1:" + Port);
                    return;
                }

                try
                {
                    // 1. Determine runtime directory:
                    // Priority A: If running from project directory (index.html, index.php & bin\php exist locally),
                    // run directly from here so any edits to HTML/PHP reflect immediately!
                    string baseDir = AppDomain.CurrentDomain.BaseDirectory;
                    bool isDevMode = File.Exists(Path.Combine(baseDir, "index.php")) &&
                                     File.Exists(Path.Combine(baseDir, "index.html")) &&
                                     File.Exists(Path.Combine(baseDir, "bin", "php", "php.exe"));

                    if (isDevMode)
                    {
                        _runtimeDir = baseDir;
                    }
                    else
                    {
                        // Priority B: Standalone mode on another PC or outside source folder.
                        // Extract embedded runtime and code to %LOCALAPPDATA%\WindowsAutomationHub\runtime
                        string localAppData = Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData);
                        string appDir = Path.Combine(localAppData, "WindowsAutomationHub");
                        _runtimeDir = Path.Combine(appDir, "runtime");

                        EnsureRuntimeExtracted(_runtimeDir);
                    }

                    // 2. Kill any stale process on port 49152
                    KillPortProcess(Port);

                    // 3. Start local PHP server
                    StartPhpServer();

                    // 4. Wait for PHP web server socket (up to 8 seconds)
                    bool serverReady = WaitForPort("127.0.0.1", Port, 8000);
                    if (!serverReady)
                    {
                        MessageBox.Show("Internal Automation Hub server failed to respond on port " + Port, "Startup Warning", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                    }

                    // 5. Open Edge App Window
                    LaunchEdge("http://127.0.0.1:" + Port);

                    // 6. Setup System Tray Icon and Context Menu
                    SetupTrayIcon();

                    // 7. Register cleanup on exit
                    AppDomain.CurrentDomain.ProcessExit += (s, e) => Cleanup();

                    // Run the Windows Message loop for the tray icon
                    Application.Run();
                }
                catch (Exception ex)
                {
                    MessageBox.Show("Automation Hub Error: " + ex.Message, "Error", MessageBoxButtons.OK, MessageBoxIcon.Error);
                }
                finally
                {
                    Cleanup();
                }
            }
        }

        private static void StartPhpServer()
        {
            string phpExe = Path.Combine(_runtimeDir, "bin", "php", "php.exe");

            if (!File.Exists(phpExe))
            {
                throw new FileNotFoundException("PHP CLI binary not found in: " + phpExe);
            }

            ProcessStartInfo phpPsi = new ProcessStartInfo
            {
                FileName = phpExe,
                Arguments = string.Format("-S 127.0.0.1:{0} -t \"{1}\" \"{2}\"", Port, _runtimeDir, Path.Combine(_runtimeDir, "index.php")),
                WorkingDirectory = _runtimeDir,
                CreateNoWindow = true,
                UseShellExecute = false,
                WindowStyle = ProcessWindowStyle.Hidden
            };

            _phpProcess = Process.Start(phpPsi);
        }

        private static void SetupTrayIcon()
        {
            _trayIcon = new NotifyIcon();
            _trayIcon.Text = "Windows Automation Hub (Active)";
            _trayIcon.Icon = GenerateTrayIcon();
            _trayIcon.Visible = true;

            ContextMenu menu = new ContextMenu();

            MenuItem openItem = new MenuItem("Open Dashboard", (s, e) => LaunchEdge("http://127.0.0.1:" + Port));
            openItem.DefaultItem = true; // Bold font
            menu.MenuItems.Add(openItem);

            menu.MenuItems.Add("-");

            menu.MenuItems.Add(new MenuItem("Open Database Folder", (s, e) => {
                string dbDir = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ApplicationData), "WindowsAutomationHub");
                if (Directory.Exists(dbDir))
                {
                    Process.Start("explorer.exe", dbDir);
                }
            }));

            menu.MenuItems.Add(new MenuItem("Restart Server", (s, e) => {
                Cleanup();
                KillPortProcess(Port);
                StartPhpServer();
                WaitForPort("127.0.0.1", Port, 5000);
                _trayIcon.ShowBalloonTip(2000, "Automation Hub", "Server restarted successfully.", ToolTipIcon.Info);
            }));

            menu.MenuItems.Add("-");

            menu.MenuItems.Add(new MenuItem("Exit Automation Hub", (s, e) => {
                _trayIcon.Visible = false;
                Cleanup();
                Application.Exit();
            }));

            _trayIcon.ContextMenu = menu;
            _trayIcon.DoubleClick += (s, e) => LaunchEdge("http://127.0.0.1:" + Port);
            _trayIcon.ShowBalloonTip(3000, "Windows Automation Hub", "Hub is running offline. Double-click tray icon to open dashboard.", ToolTipIcon.Info);
        }

        private static Icon GenerateTrayIcon()
        {
            Bitmap bmp = new Bitmap(32, 32);
            using (Graphics g = Graphics.FromImage(bmp))
            {
                g.SmoothingMode = SmoothingMode.AntiAlias;
                using (Brush b = new SolidBrush(Color.FromArgb(79, 70, 229)))
                {
                    g.FillEllipse(b, 1, 1, 30, 30);
                }
                using (Pen p = new Pen(Color.FromArgb(129, 140, 248), 2))
                {
                    g.DrawEllipse(p, 1, 1, 30, 30);
                }
                PointF[] points = new PointF[] {
                    new PointF(12, 9),
                    new PointF(23, 16),
                    new PointF(12, 23)
                };
                using (Brush b = new SolidBrush(Color.White))
                {
                    g.FillPolygon(b, points);
                }
            }
            return Icon.FromHandle(bmp.GetHicon());
        }

        private static void EnsureRuntimeExtracted(string runtimeDir)
        {
            string markerFile = Path.Combine(runtimeDir, ".extracted_version");
            string exePath = Assembly.GetExecutingAssembly().Location;
            string expectedVersion = File.Exists(exePath) ? File.GetLastWriteTimeUtc(exePath).Ticks.ToString() : "v1";

            // If runtime directory exists, check cache
            if (Directory.Exists(runtimeDir) && File.Exists(markerFile))
            {
                try
                {
                    string currentVersion = File.ReadAllText(markerFile).Trim();
                    if (currentVersion == expectedVersion && File.Exists(Path.Combine(runtimeDir, "bin", "php", "php.exe")))
                    {
                        // Ensure index.html and index.php are up-to-date with embedded versions
                        ExtractEmbeddedFile("index.html", Path.Combine(runtimeDir, "index.html"));
                        ExtractEmbeddedFile("index.php", Path.Combine(runtimeDir, "index.php"));
                        return; // Cache valid, instant start!
                    }
                }
                catch { }
            }

            if (!Directory.Exists(runtimeDir))
            {
                Directory.CreateDirectory(runtimeDir);
            }

            // Extract PHP runtime (from php_runtime.zip or legacy payload.zip)
            Assembly assembly = Assembly.GetExecutingAssembly();
            using (Stream phpStream = assembly.GetManifestResourceStream("php_runtime.zip"))
            {
                if (phpStream != null)
                {
                    using (ZipArchive archive = new ZipArchive(phpStream, ZipArchiveMode.Read))
                    {
                        archive.ExtractToDirectory(runtimeDir);
                    }
                }
                else
                {
                    // Fallback to payload.zip if present
                    using (Stream payloadStream = assembly.GetManifestResourceStream("payload.zip"))
                    {
                        if (payloadStream != null)
                        {
                            using (ZipArchive archive = new ZipArchive(payloadStream, ZipArchiveMode.Read))
                            {
                                archive.ExtractToDirectory(runtimeDir);
                            }
                        }
                    }
                }
            }

            // Extract latest code files
            ExtractEmbeddedFile("index.html", Path.Combine(runtimeDir, "index.html"));
            ExtractEmbeddedFile("index.php", Path.Combine(runtimeDir, "index.php"));

            File.WriteAllText(markerFile, expectedVersion);
        }

        private static void ExtractEmbeddedFile(string resourceName, string targetPath)
        {
            try
            {
                Assembly assembly = Assembly.GetExecutingAssembly();
                using (Stream stream = assembly.GetManifestResourceStream(resourceName))
                {
                    if (stream != null)
                    {
                        using (FileStream fs = new FileStream(targetPath, FileMode.Create, FileAccess.Write))
                        {
                            stream.CopyTo(fs);
                        }
                    }
                }
            }
            catch { }
        }

        private static bool WaitForPort(string host, int port, int timeoutMs)
        {
            int elapsed = 0;
            while (elapsed < timeoutMs)
            {
                try
                {
                    using (TcpClient client = new TcpClient())
                    {
                        var result = client.BeginConnect(host, port, null, null);
                        bool success = result.AsyncWaitHandle.WaitOne(300);
                        if (success)
                        {
                            client.EndConnect(result);
                            return true;
                        }
                    }
                }
                catch { }

                Thread.Sleep(150);
                elapsed += 450;
            }
            return false;
        }

        private static void KillPortProcess(int port)
        {
            try
            {
                ProcessStartInfo psi = new ProcessStartInfo
                {
                    FileName = "cmd.exe",
                    Arguments = string.Format("/c for /f \"tokens=5\" %a in ('netstat -aon ^| findstr /R /C:\":{0} \"') do if not \"%a\"==\"0\" taskkill /f /pid %a >nul 2>&1", port),
                    CreateNoWindow = true,
                    UseShellExecute = false,
                    WindowStyle = ProcessWindowStyle.Hidden
                };
                Process proc = Process.Start(psi);
                if (proc != null)
                {
                    proc.WaitForExit(3000);
                }
            }
            catch { }
        }

        private static void LaunchEdge(string url)
        {
            string[] possiblePaths = new string[]
            {
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFilesX86), "Microsoft\\Edge\\Application\\msedge.exe"),
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles), "Microsoft\\Edge\\Application\\msedge.exe"),
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Microsoft\\Edge\\Application\\msedge.exe")
            };

            string edgeExe = null;
            foreach (var path in possiblePaths)
            {
                if (File.Exists(path))
                {
                    edgeExe = path;
                    break;
                }
            }

            if (edgeExe != null)
            {
                ProcessStartInfo psi = new ProcessStartInfo
                {
                    FileName = edgeExe,
                    Arguments = "--app=" + url,
                    UseShellExecute = false
                };
                Process.Start(psi);
            }
            else
            {
                // Fallback to default browser
                ProcessStartInfo psi = new ProcessStartInfo
                {
                    FileName = url,
                    UseShellExecute = true
                };
                Process.Start(psi);
            }
        }

        private static void Cleanup()
        {
            if (_phpProcess != null && !_phpProcess.HasExited)
            {
                try
                {
                    _phpProcess.Kill();
                    _phpProcess.Dispose();
                    _phpProcess = null;
                }
                catch { }
            }
        }
    }
}
