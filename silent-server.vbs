' Runs Photo Finder's web server (Apache httpd with PHP, on 127.0.0.1 only) in a hidden window.
' Started by the PhotoFinderServer scheduled task at sign-in and by launch.vbs on demand.
' Installed copies only: a source checkout under XAMPP is served by XAMPP's Apache instead.
'
' The port: the one used last time, 8765 the first time. If another program has it, the next free
' one is used and remembered, so bookmarks keep working. Apache itself decides whether a port is
' free (it reports AH00072 when it cannot have it): any other test could disagree with it.
' server-port.txt in the data folder holds the port and, on its second line, an id made for this
' start ("none-..." when no start worked). api.php?action=version repeats the id, so launch.vbs and install.ps1 can tell this server
' from another program, or another Windows user's Photo Finder, on the same port.
Option Explicit
Const DEFAULT_PORT = 8765
Dim shell, fso, env, scriptDir, httpd, dataDir, serverLog, startLog, portFile, appFwd, cmd
Dim savedPort, savedId, ports, i, tries, result
Set fso = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")
scriptDir = fso.GetParentFolderName(WScript.ScriptFullName)
httpd = scriptDir & "\apache\bin\httpd.exe"
If Not fso.FileExists(httpd) Then WScript.Quit 1

' Same rule as pf_data_dir() in lib/util.php (installed copy => %LOCALAPPDATA%\Photo Finder).
dataDir = shell.ExpandEnvironmentStrings("%PHOTOFINDER_DATA%")
If dataDir = "%PHOTOFINDER_DATA%" Or dataDir = "" Then
    If fso.FileExists(scriptDir & "\unins000.exe") Then
        dataDir = shell.ExpandEnvironmentStrings("%LOCALAPPDATA%") & "\Photo Finder"
    Else
        dataDir = scriptDir & "\data"
    End If
End If
If Not fso.FolderExists(dataDir) Then fso.CreateFolder(dataDir)
portFile = dataDir & "\server-port.txt"
' Anything Apache prints before its error log is open (a broken config, say) lands here.
startLog = dataDir & "\server-start.log"

Function ReadText(path)
    On Error Resume Next
    ReadText = ""
    If fso.FileExists(path) Then ReadText = fso.OpenTextFile(path, 1).ReadAll
    On Error GoTo 0
End Function

Sub ReadPortFile(port, id)
    Dim lines
    port = 0 : id = ""
    lines = Split(Replace(ReadText(portFile), vbCr, ""), vbLf)
    If UBound(lines) < 1 Then Exit Sub
    If Not IsNumeric(lines(0)) Or Len(lines(0)) > 5 Then Exit Sub
    If CLng(lines(0)) < 1024 Or CLng(lines(0)) > 65535 Then Exit Sub
    port = CLng(lines(0)) : id = Trim(lines(1))
End Sub

Function ServerUp(port, id)
    Dim http
    ServerUp = False
    If port = 0 Or id = "" Then Exit Function
    On Error Resume Next
    Set http = CreateObject("MSXML2.ServerXMLHTTP.6.0")
    http.setTimeouts 1000, 1000, 2000, 2000
    http.Open "GET", "http://127.0.0.1:" & port & "/api.php?action=version", False
    http.Send
    If Err.Number = 0 Then
        If http.Status = 200 Then ServerUp = (InStr(http.responseText, """instance"":""" & id & """") > 0)
    End If
    On Error GoTo 0
End Function

Function OwnServerRunning()
    ' This copy's httpd.exe. (The path of another user's processes is not visible here.)
    Dim p
    OwnServerRunning = False
    On Error Resume Next
    For Each p In GetObject("winmgmts:\\.\root\cimv2").ExecQuery("SELECT ExecutablePath FROM Win32_Process WHERE Name='httpd.exe'")
        If LCase(p.ExecutablePath & "") = LCase(httpd) Then OwnServerRunning = True
    Next
    On Error GoTo 0
End Function

Function NewId()
    Dim t
    NewId = ""
    For t = 1 To 16 : NewId = NewId & LCase(Hex(Int(Rnd * 16))) : Next
End Function

Sub WritePortFile(port, id)
    Dim f
    Set f = fso.CreateTextFile(portFile, True)
    f.Write port & vbCrLf & id & vbCrLf
    f.Close
End Sub

' Starts Apache on a port. "up", "taken" (another program has the port), "stopped" (it failed for
' another reason, see server-start.log) or "slow" (still running, not answering after 30 s).
Function StartOn(port)
    Dim id, t, log
    id = NewId()
    On Error Resume Next
    fso.DeleteFile startLog, True
    On Error GoTo 0
    WritePortFile port, id
    env("PF_PORT") = CStr(port)
    env("PF_INSTANCE") = id
    shell.Run cmd, 0, False
    For t = 1 To 120
        WScript.Sleep 250
        log = ReadText(startLog)
        If InStr(log, "[web server stopped]") > 0 Then
            If InStr(log, "AH00072") > 0 Then StartOn = "taken" Else StartOn = "stopped"
            Exit Function
        End If
        If ServerUp(port, id) Then StartOn = "up" : Exit Function
    Next
    StartOn = "slow"
End Function

' Already running: nothing to do. One that was just stopped gets a moment to go away.
ReadPortFile savedPort, savedId
For i = 1 To 20
    If ServerUp(savedPort, savedId) Then WScript.Quit 0
    If Not OwnServerRunning() Then Exit For
    WScript.Sleep 250
Next
If OwnServerRunning() Then WScript.Quit 2
If savedPort = 0 Then savedPort = DEFAULT_PORT

' Apache's error log. Start it fresh once it passes 1 MB so it can never grow without bound.
serverLog = dataDir & "\server.log"
On Error Resume Next
If fso.FileExists(serverLog) Then
    If fso.GetFile(serverLog).Size > 1048576 Then fso.DeleteFile serverLog, True
End If
On Error GoTo 0

' httpd.conf reads these (forward slashes: Apache's path syntax). PHP's own DLLs (OpenSSL,
' libssh2, ...) are found through PATH.
Set env = shell.Environment("Process")
appFwd = Replace(scriptDir, "\", "/")
env("PF_APP") = appFwd
env("PF_DATA") = Replace(dataDir, "\", "/")
env("PATH") = scriptDir & "\php;" & env("PATH")

cmd = "cmd /c """ & """" & httpd & """" & " -d """ & appFwd & "/apache""" & " -f conf/httpd.conf > """ & startLog & """ 2>&1" & _
      " || echo [web server stopped]>> """ & startLog & """"""
shell.CurrentDirectory = scriptDir

' Last time's port, the usual one, a few like it, then any. (All are clear of the ports browsers
' refuse to open and, up to 48999, of the range Windows hands out to other programs.)
Randomize
ports = Array(savedPort, DEFAULT_PORT, 18765, 28765, 38765, 0, 0, 0, 0, 0)
For i = 0 To UBound(ports)
    If ports(i) = 0 Then ports(i) = 20000 + Int(Rnd * 29000)
    If i = 0 Or ports(i) <> savedPort Then
        ' Last time's port is worth a short wait: a server that just stopped can still hold it.
        tries = 1
        If i = 0 Then tries = 2
        Do
            result = StartOn(ports(i))
            tries = tries - 1
            If result <> "taken" Or tries = 0 Then Exit Do
            WScript.Sleep 1000
        Loop
        If result = "up" Then WScript.Quit 0
        If result <> "taken" Then Exit For
    End If
Next
' Not started: say so (launch.vbs stops waiting), and try last time's port first next time. A slow
' one may still come up, so its port and id stay.
If result <> "slow" Then WritePortFile savedPort, "none-" & NewId()
WScript.Quit 1
