import AppKit

final class AppDelegate: NSObject, NSApplicationDelegate {
    private var main: MainWindow?

    func applicationDidFinishLaunching(_ notification: Notification) {
        guard let site = readSite() else {
            let alert = NSAlert()
            alert.messageText = "The site address is not valid"
            alert.informativeText = "SiteUrl must start with https://"
            alert.runModal()
            NSApp.terminate(nil)
            return
        }
        let main = MainWindow(site: site)
        self.main = main
        NSApp.mainMenu = buildMenu(for: main)
        main.open()
        NSApp.activate(ignoringOtherApps: true)
    }

    func applicationShouldTerminateAfterLastWindowClosed(_ sender: NSApplication) -> Bool { true }
    func applicationSupportsSecureRestorableState(_ app: NSApplication) -> Bool { true }

    /// From Info.plist. `-SiteUrl <address>` on the command line replaces it, for tests.
    private func readSite() -> URL? {
        let text = UserDefaults.standard.volatileDomain(forName: UserDefaults.argumentDomain)["SiteUrl"] as? String
            ?? Bundle.main.object(forInfoDictionaryKey: "SiteUrl") as? String
        guard let url = text.flatMap(URL.init(string:)), let host = url.host else { return nil }
        let local = url.scheme == "http" && ["127.0.0.1", "localhost"].contains(host)
        return url.scheme == "https" || local ? url : nil
    }

    private func buildMenu(for main: MainWindow) -> NSMenu {
        let bar = NSMenu()
        func menu(_ title: String, _ items: [NSMenuItem]) -> NSMenu {
            let menu = NSMenu(title: title)
            items.forEach(menu.addItem)
            let holder = NSMenuItem()
            holder.submenu = menu
            bar.addItem(holder)
            return menu
        }
        func item(_ title: String, _ action: Selector, _ key: String = "", _ target: AnyObject? = nil,
                  _ modifiers: NSEvent.ModifierFlags = .command) -> NSMenuItem {
            let item = NSMenuItem(title: title, action: action, keyEquivalent: key)
            item.keyEquivalentModifierMask = modifiers
            item.target = target
            return item
        }

        _ = menu("Medimine MHS", [
            item("About Medimine MHS", #selector(NSApplication.orderFrontStandardAboutPanel(_:))),
            .separator(),
            item("Hide Medimine MHS", #selector(NSApplication.hide(_:)), "h"),
            item("Hide Others", #selector(NSApplication.hideOtherApplications(_:)), "h", nil, [.command, .option]),
            item("Show All", #selector(NSApplication.unhideAllApplications(_:))),
            .separator(),
            item("Quit Medimine MHS", #selector(NSApplication.terminate(_:)), "q"),
        ])
        _ = menu("File", [
            item("Print…", #selector(MainWindow.printPage), "p", main),
            .separator(),
            item("Close", #selector(NSWindow.performClose(_:)), "w"),
        ])
        // Without this menu, copy and paste do not work in the page.
        _ = menu("Edit", [
            item("Undo", Selector(("undo:")), "z"),
            item("Redo", Selector(("redo:")), "z", nil, [.command, .shift]),
            .separator(),
            item("Cut", #selector(NSText.cut(_:)), "x"),
            item("Copy", #selector(NSText.copy(_:)), "c"),
            item("Paste", #selector(NSText.paste(_:)), "v"),
            item("Select All", #selector(NSText.selectAll(_:)), "a"),
        ])
        _ = menu("View", [
            item("Back", #selector(MainWindow.goBack), "[", main),
            item("Home", #selector(MainWindow.goHome), "h", main, [.command, .shift]),
            item("Refresh", #selector(MainWindow.refresh), "r", main),
            .separator(),
            item("Actual Size", #selector(MainWindow.actualSize), "0", main),
            item("Zoom In", #selector(MainWindow.zoomIn), "+", main),
            item("Zoom Out", #selector(MainWindow.zoomOut), "-", main),
            .separator(),
            item("Enter Full Screen", #selector(NSWindow.toggleFullScreen(_:)), "f", nil, [.command, .control]),
        ])
        NSApp.windowsMenu = menu("Window", [
            item("Minimize", #selector(NSWindow.performMiniaturize(_:)), "m"),
            item("Zoom", #selector(NSWindow.performZoom(_:))),
        ])
        return bar
    }
}
