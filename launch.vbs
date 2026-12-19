' Start-menu / desktop launcher: makes sure the web server is up, then opens the app.
' The port is in server-port.txt, written by silent-server.vbs (see there), which picks another
' one when a different program has the usual 8765.
Option Explicit
Dim shell, fso, scriptDir, dataDir, url, log, why, before, current, giveUpAt
Set fso = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")
scriptDir = fso.GetParentFolderName(WScript.ScriptFullName)

' Same rule as pf_data_dir() in lib/util.php.
dataDir = shell.ExpandEnvironmentStrings("%PHOTOFINDER_DATA%")
If dataDir = "%PHOTOFINDER_DATA%" Or dataDir = "" Then
    If fso.FileExists(scriptDir & "\unins000.exe") Then
        dataDir = shell.ExpandEnvironmentStrings("%LOCALAPPDATA%") & "\Photo Finder"
    Else
        dataDir = scriptDir & "\data"
    End If
End If

Function ReadText(path)
    On Error Resume Next
    ReadText = ""
    If fso.FileExists(path) Then ReadText = fso.OpenTextFile(path, 1).ReadAll
    On Error GoTo 0
End Function

' True (and url set) when this copy's server answers. The id on the second line of the file must
' come back: on that port could be another program, or another Windows user's Photo Finder.
Function ServerUp()
    Dim lines, http
    ServerUp = False
    lines = Split(Replace(ReadText(dataDir & "\server-port.txt"), vbCr, ""), vbLf)
    If UBound(lines) < 1 Then Exit Function
    If Not IsNumeric(lines(0)) Or Trim(lines(1)) = "" Then Exit Function
    url = "http://127.0.0.1:" & Trim(lines(0)) & "/"
    On Error Resume Next
    Set http = CreateObject("MSXML2.ServerXMLHTTP.6.0")
    http.setTimeouts 1000, 1000, 2000, 2000
    http.Open "GET", url & "api.php?action=version", False
    http.Send
    If Err.Number = 0 Then
        If http.Status = 200 Then ServerUp = (InStr(http.responseText, """instance"":""" & Trim(lines(1)) & """") > 0)
    End If
    On Error GoTo 0
End Function

before = ReadText(dataDir & "\server-port.txt")
If Not ServerUp() Then
    ' Prefer the scheduled task (one server per user, survives this script); fall back to a direct start.
    If shell.Run("schtasks.exe /run /tn PhotoFinderServer", 0, True) <> 0 Then
        shell.Run "wscript.exe """ & scriptDir & "\silent-server.vbs""", 0, False
    End If
    ' A first start can be slow (antivirus), and a taken port means another try. silent-server.vbs
    ' writes a new "none-..." id when it gives up.
    giveUpAt = DateAdd("s", 75, Now)
    Do
        WScript.Sleep 250
        If ServerUp() Then Exit Do
        current = ReadText(dataDir & "\server-port.txt")
        If InStr(current, "none-") > 0 And current <> before Then Exit Do
    Loop While Now < giveUpAt
End If
If ServerUp() Then
    shell.Run url
Else
    log = Trim(ReadText(dataDir & "\server-start.log"))
    If InStr(log, "AH00072") > 0 Then
        why = "Every network port it tried is in use by another program. Restart the PC, then open Photo Finder again."
    ElseIf InStr(log, "[web server stopped]") > 0 Then
        why = "Its web server stopped with this message:" & vbCrLf & vbCrLf & Left(log, 600)
    Else
        why = "Its web server is not answering yet. Wait a minute, then open Photo Finder again. If that does not help, restart the PC."
    End If
    MsgBox "Photo Finder could not start." & vbCrLf & vbCrLf & why & vbCrLf & vbCrLf & _
           "Log files: " & dataDir, vbExclamation, "Photo Finder"
End If
