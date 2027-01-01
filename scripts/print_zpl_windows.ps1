param(
    [Parameter(Mandatory = $true)][string]$Printer,
    [Parameter(Mandatory = $true)][string]$File
)

if (-not (Test-Path -LiteralPath $File)) {
    throw "ZPL file not found: $File"
}

$bytes = [System.IO.File]::ReadAllBytes($File)
if ($bytes.Length -lt 4) {
    throw "ZPL file is empty"
}

if (-not ([System.Management.Automation.PSTypeName]'WccRawPrinterHelper').Type) {
    Add-Type -TypeDefinition @"
using System;
using System.Runtime.InteropServices;
public class WccRawPrinterHelper {
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Ansi)]
    public class DOCINFOA {
        [MarshalAs(UnmanagedType.LPStr)] public string pDocName;
        [MarshalAs(UnmanagedType.LPStr)] public string pOutputFile;
        [MarshalAs(UnmanagedType.LPStr)] public string pDataType;
    }
    [DllImport("winspool.drv", EntryPoint = "OpenPrinterA", SetLastError = true, CharSet = CharSet.Ansi)]
    public static extern bool OpenPrinter(string szPrinter, out IntPtr hPrinter, IntPtr pd);
    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool ClosePrinter(IntPtr hPrinter);
    [DllImport("winspool.drv", EntryPoint = "StartDocPrinterA", SetLastError = true, CharSet = CharSet.Ansi)]
    public static extern bool StartDocPrinter(IntPtr hPrinter, int level, [In] DOCINFOA di);
    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool EndDocPrinter(IntPtr hPrinter);
    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool StartPagePrinter(IntPtr hPrinter);
    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool EndPagePrinter(IntPtr hPrinter);
    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool WritePrinter(IntPtr hPrinter, IntPtr pBytes, int dwCount, out int dwWritten);
}
"@
}

$h = [IntPtr]::Zero
if (-not [WccRawPrinterHelper]::OpenPrinter($Printer, [ref]$h, [IntPtr]::Zero)) {
    throw "OpenPrinter failed for '$Printer' (Win32 $($([Runtime.InteropServices.Marshal]::GetLastWin32Error())))"
}
try {
    $di = New-Object WccRawPrinterHelper+DOCINFOA
    $di.pDocName = "WCC ZPL"
    $di.pDataType = "RAW"
    if (-not [WccRawPrinterHelper]::StartDocPrinter($h, 1, $di)) {
        throw "StartDocPrinter failed (Win32 $($([Runtime.InteropServices.Marshal]::GetLastWin32Error())))"
    }
    [void][WccRawPrinterHelper]::StartPagePrinter($h)
    $ptr = [Runtime.InteropServices.Marshal]::AllocHGlobal($bytes.Length)
    try {
        [Runtime.InteropServices.Marshal]::Copy($bytes, 0, $ptr, $bytes.Length)
        $written = 0
        if (-not [WccRawPrinterHelper]::WritePrinter($h, $ptr, $bytes.Length, [ref]$written)) {
            throw "WritePrinter failed (Win32 $($([Runtime.InteropServices.Marshal]::GetLastWin32Error())))"
        }
        if ($written -ne $bytes.Length) {
            throw "WritePrinter incomplete ($written of $($bytes.Length))"
        }
    } finally {
        [Runtime.InteropServices.Marshal]::FreeHGlobal($ptr)
    }
    [void][WccRawPrinterHelper]::EndPagePrinter($h)
    [void][WccRawPrinterHelper]::EndDocPrinter($h)
} finally {
    [void][WccRawPrinterHelper]::ClosePrinter($h)
}
Write-Output "OK $written"
