# Package-owned native path proof (no consumer scripts or shell interpolation).
param([Parameter(Mandatory=$true)][string] $Path,
      [Parameter(Mandatory=$true)][ValidateSet('file','directory')][string] $Kind)
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
try {
    Add-Type -TypeDefinition @'
using System;
using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Text;
using Microsoft.Win32.SafeHandles;
public static class BracketSmithNative {
    [StructLayout(LayoutKind.Sequential)]
    private struct Info {
        public uint Attributes;
        public System.Runtime.InteropServices.ComTypes.FILETIME Creation;
        public System.Runtime.InteropServices.ComTypes.FILETIME Access;
        public System.Runtime.InteropServices.ComTypes.FILETIME Write;
        public uint Volume, SizeHigh, SizeLow, Links, IndexHigh, IndexLow;
    }
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern SafeFileHandle CreateFile(string name, uint access, uint share,
        IntPtr security, uint create, uint flags, IntPtr template);
    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern bool GetFileInformationByHandle(SafeFileHandle handle, out Info info);
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern uint GetFinalPathNameByHandle(SafeFileHandle handle, StringBuilder path, uint length, uint flags);
    public static string Inspect(string name, bool file) {
        using (var h = CreateFile(name, 0, 7, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero)) {
            if (h.IsInvalid) throw new Win32Exception(Marshal.GetLastWin32Error());
            Info info;
            if (!GetFileInformationByHandle(h, out info)) throw new Win32Exception(Marshal.GetLastWin32Error());
            if ((info.Attributes & 0x400) != 0 || (((info.Attributes & 0x10) == 0) != file) ||
                (file && info.Links != 1)) throw new InvalidOperationException("Identity");
            var path = new StringBuilder(32768);
            uint count = GetFinalPathNameByHandle(h, path, (uint)path.Capacity, 0);
            if (count == 0 || count >= path.Capacity) throw new Win32Exception(Marshal.GetLastWin32Error());
            string value = path.ToString();
            if (!value.StartsWith(@"\\?\") || value.Length < 7 || value[5] != ':') throw new InvalidOperationException("Identity");
            if (!String.Equals(value.Substring(4).TrimEnd('\\'), name.TrimEnd('\\'), StringComparison.OrdinalIgnoreCase)) throw new InvalidOperationException("Identity");
            return info.Volume.ToString("X") + ":" + info.IndexHigh.ToString("X") + ":" + info.IndexLow.ToString("X");
        }
    }
}
'@

    $target = [IO.Path]::GetFullPath($Path)
    $volume = [IO.Path]::GetPathRoot($target)
    $drive = [IO.DriveInfo]::new($volume)
    if ($drive.DriveType -ne [IO.DriveType]::Fixed -or $drive.DriveFormat -ne 'NTFS') { throw 'Volume' }
    $current = $volume
    $identity = [BracketSmithNative]::Inspect($current, $false)
    $parts = $target.Substring($volume.Length).Split('\', [StringSplitOptions]::RemoveEmptyEntries)
    for ($i = 0; $i -lt $parts.Count; $i++) {
        $current = [IO.Path]::Combine($current, $parts[$i])
        $identity = [BracketSmithNative]::Inspect($current, ($Kind -eq 'file' -and $i -eq ($parts.Count - 1)))
    }
    Write-Output $identity
} catch { Write-Output 'unsafe'; exit 1 }
