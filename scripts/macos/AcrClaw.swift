// ACR-Claw başlatıcısı — AcrClaw.app/Contents/MacOS/AcrClaw (23.10.2026, runner 1.3.8)
//
// Evrensel ikili (arm64 + x86_64): paket betiği her pakette bu kaynaktan derler (scripts/macos/build-acrclaw.sh).
// En düşük macOS, Info.plist'teki LSMinimumSystemVersion'dır (tek kaynak). Eski ikili (87b4c1c; kaynağı repoda
// yoktu) yalnız arm64 ve macOS 26+ içindi: Intel Mac'te ve macOS 15 ve öncesinde açılmıyordu.
//
// Davranış eskisiyle aynı:
//   AcrClaw         → Config Manager: ~/miniforge3/bin/python3 (yoksa /usr/bin/python3) ~/scripts/config-manager.py
//   AcrClaw --run   → runner turu: /bin/bash ~/scripts/mac.sh (eski LaunchAgent'lar bu kipi çağırabilir)
// İşler exec ile DEĞİL, alt süreç olarak başlar ve beklenir: macOS erişilebilirlik ve otomasyon izinlerini AcrClaw'a
// bağlar, alt süreçlerin osascript çağrıları bu izni miras alır (87b4c1c'nin nedeni). Çıkış kodu alt sürecinkidir.
//
// Tek kopya denetimi config-manager.py'dedir (check_single_instance: kilitteki PID'in gerçekten config-manager
// olduğuna bakar, açık pencereyi öne getirir). Eski ikili bunu ayrıca ve yalnız kill(pid, 0) ile yapıyordu: kilitteki
// numara başka bir programa geçince o programı öne getirip çıkıyor, pencere hiç açılmıyordu (0097a9a yalnız
// config-manager.py'yi düzeltmişti).
import Foundation

/// Ev klasörü: HOME (launchd ve Finder verir; testler sahte ev verir), yoksa sistemin bildiği ev.
func homeDirectory() -> String {
    if let home = ProcessInfo.processInfo.environment["HOME"], home.hasPrefix("/") {
        return home
    }
    return NSHomeDirectory()
}

func fail(_ message: String) {
    FileHandle.standardError.write(("AcrClaw: " + message + "\n").data(using: .utf8)!)
}

/// Alt süreci başlatır, bitmesini bekler, çıkış kodunu döndürür. Başlatılamazsa 127.
func run(_ executable: String, _ arguments: [String]) -> Int32 {
    let process = Process()
    process.executableURL = URL(fileURLWithPath: executable)
    process.arguments = arguments
    process.environment = ProcessInfo.processInfo.environment
    do {
        try process.run()
    } catch {
        fail("\(executable) başlatılamadı: \(error.localizedDescription)")
        return 127
    }
    process.waitUntilExit()
    return process.terminationStatus
}

let scripts = homeDirectory() + "/scripts"

if CommandLine.arguments.dropFirst().first == "--run" {
    exit(run("/bin/bash", [scripts + "/mac.sh"]))
}

let configManager = scripts + "/config-manager.py"
guard FileManager.default.fileExists(atPath: configManager) else {
    fail("\(configManager) yok — önce AcrClawSetup ile kurun.")
    exit(1)
}
let miniforge = homeDirectory() + "/miniforge3/bin/python3"
let python = FileManager.default.isExecutableFile(atPath: miniforge) ? miniforge : "/usr/bin/python3"
exit(run(python, [configManager]))
