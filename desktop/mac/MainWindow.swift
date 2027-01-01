import AppKit
import WebKit

/// One window: a slim toolbar above the live MHS site.
final class MainWindow: NSObject {
    private let site: URL
    private let window: NSWindow
    private let web: WKWebView
    private let notice = NoticeView()
    private let saved = SavedBar()
    private var lastAddress: URL
    private var retried = false
    private var downloads: [ObjectIdentifier: URL] = [:]
    private var watching: NSKeyValueObservation?

    init(site: URL) {
        self.site = site
        lastAddress = site
        web = WKWebView(frame: .zero, configuration: WKWebViewConfiguration())
        window = NSWindow(contentRect: NSRect(x: 0, y: 0, width: 1200, height: 760),
                          styleMask: [.titled, .closable, .miniaturizable, .resizable],
                          backing: .buffered, defer: false)
        super.init()

        web.navigationDelegate = self
        web.uiDelegate = self
        web.allowsBackForwardNavigationGestures = true
        web.allowsMagnification = true

        let content = NSStackView(views: [web, notice, saved])
        content.orientation = .vertical
        content.spacing = 0
        content.alignment = .width
        content.distribution = .fill
        content.detachesHiddenViews = true
        window.contentView = content

        window.title = "Medimine MHS"
        window.isReleasedWhenClosed = false
        window.minSize = NSSize(width: 480, height: 400)
        window.tabbingMode = .disallowed
        let toolbar = NSToolbar(identifier: "main")
        toolbar.delegate = self
        toolbar.displayMode = .iconAndLabel
        toolbar.allowsUserCustomization = false
        window.toolbar = toolbar
        window.toolbarStyle = .expanded

        watching = web.observe(\.canGoBack) { [weak self] _, _ in
            DispatchQueue.main.async { self?.window.toolbar?.validateVisibleItems() }
        }
    }

    func open() {
        // Fills the screen the first time, then reopens where the person left it.
        if !window.setFrameUsingName("main"), let screen = NSScreen.main {
            window.setFrame(screen.visibleFrame, display: false)
        }
        window.setFrameAutosaveName("main")
        showNotice("Opening Medimine MHS…")
        window.makeKeyAndOrderFront(nil)
        go(site)
    }

    // MARK: Buttons

    @objc func goBack() { web.goBack() }
    @objc func goHome() { go(site) }
    @objc func refresh() { if web.isHidden { go(lastAddress) } else { web.reload() } }
    @objc func actualSize() { web.pageZoom = 1 }
    @objc func zoomIn() { web.pageZoom = min(web.pageZoom + 0.1, 3) }
    @objc func zoomOut() { web.pageZoom = max(web.pageZoom - 0.1, 0.5) }

    @objc func printPage() {
        let info = NSPrintInfo.shared.copy() as! NSPrintInfo
        info.horizontalPagination = .fit
        info.verticalPagination = .automatic
        info.isHorizontallyCentered = false
        info.isVerticallyCentered = false
        let job = web.printOperation(with: info)
        job.view?.frame = web.bounds   // without a size WebKit prints nothing
        job.runModal(for: window, delegate: nil, didRun: nil, contextInfo: nil)
    }

    private func go(_ address: URL) {
        lastAddress = address
        web.load(URLRequest(url: address))
    }

    // MARK: Page or message

    private func showNotice(_ title: String, _ text: String = "", button: String? = nil, action: (() -> Void)? = nil) {
        notice.show(title, text, button: button, action: action)
        web.isHidden = true
        notice.isHidden = false
        window.toolbar?.validateVisibleItems()
    }

    private func showPage() {
        guard web.isHidden else { return }
        notice.isHidden = true
        web.isHidden = false
        window.makeFirstResponder(web)
        window.toolbar?.validateVisibleItems()
    }

    private func isOurs(_ address: URL) -> Bool {
        address.scheme == site.scheme && address.host == site.host && address.port == site.port
    }

    private func openOutside(_ address: URL) {
        if ["https", "http", "mailto", "tel"].contains(address.scheme ?? "") { NSWorkspace.shared.open(address) }
    }

    private func failed(_ error: Error) {
        let error = error as NSError
        // Other domains and "cancelled" mean a newer page, a download or a link sent outside. The page stays.
        guard error.domain == NSURLErrorDomain, error.code != NSURLErrorCancelled else { return }
        if (NSURLErrorClientCertificateRequired...NSURLErrorSecureConnectionFailed).contains(error.code) {
            showNotice("MHS can't be opened safely",
                       "The secure connection failed. Check this Mac's date and time, or try another internet connection.",
                       button: "Try again") { [weak self] in self?.refresh() }
            return
        }
        if !retried {   // one quiet retry covers a short drop
            retried = true
            let address = lastAddress
            DispatchQueue.main.asyncAfter(deadline: .now() + 1.5) { [weak self] in
                guard let self, self.lastAddress == address else { return }
                self.go(address)
            }
            return
        }
        showNotice("MHS can't be reached", "Check this Mac's internet connection, then try again.",
                   button: "Try again") { [weak self] in self?.refresh() }
    }
}

// MARK: - Which pages open here

extension MainWindow: WKNavigationDelegate {
    func webView(_ webView: WKWebView, decidePolicyFor action: WKNavigationAction,
                 decisionHandler: @escaping (WKNavigationActionPolicy) -> Void) {
        guard let address = action.request.url else { return decisionHandler(.cancel) }
        // No target frame: a new-window link, decided in createWebViewWith. Frames inside a page load normally.
        guard let frame = action.targetFrame, frame.isMainFrame else { return decisionHandler(.allow) }
        if isOurs(address) || address.scheme == "blob" || address.scheme == "about" {
            if action.shouldPerformDownload { return decisionHandler(.download) }
            if isOurs(address) { lastAddress = address }
            return decisionHandler(.allow)
        }
        // Only MHS itself is shown in this window. Everything else belongs in the normal browser.
        decisionHandler(.cancel)
        if action.navigationType == .linkActivated { openOutside(address) }
    }

    func webView(_ webView: WKWebView, decidePolicyFor response: WKNavigationResponse,
                 decisionHandler: @escaping (WKNavigationResponsePolicy) -> Void) {
        let disposition = (response.response as? HTTPURLResponse)?.value(forHTTPHeaderField: "Content-Disposition") ?? ""
        let attached = disposition.lowercased().hasPrefix("attachment")
        decisionHandler(attached || !response.canShowMIMEType ? .download : .allow)
    }

    func webView(_ webView: WKWebView, navigationAction: WKNavigationAction, didBecome download: WKDownload) {
        download.delegate = self
    }

    func webView(_ webView: WKWebView, navigationResponse: WKNavigationResponse, didBecome download: WKDownload) {
        download.delegate = self
        // The page did not change, so Refresh must reload the page and not the file.
        if let page = web.url { lastAddress = page }
    }

    func webView(_ webView: WKWebView, didFinish navigation: WKNavigation!) {
        retried = false
        showPage()
    }

    func webView(_ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: Error) {
        failed(error)
    }

    func webView(_ webView: WKWebView, didFail navigation: WKNavigation!, withError error: Error) { failed(error) }

    func webViewWebContentProcessDidTerminate(_ webView: WKWebView) {
        showNotice("This page stopped working", "Anything not yet saved may need to be typed again.",
                   button: "Open it again") { [weak self] in self?.refresh() }
    }
}

// MARK: - Things a page asks for

extension MainWindow: WKUIDelegate {
    func webView(_ webView: WKWebView, createWebViewWith configuration: WKWebViewConfiguration,
                 for action: WKNavigationAction, windowFeatures: WKWindowFeatures) -> WKWebView? {
        if let address = action.request.url {
            if isOurs(address) { go(address) } else { openOutside(address) }
        }
        return nil
    }

    func webView(_ webView: WKWebView, runOpenPanelWith parameters: WKOpenPanelParameters,
                 initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping ([URL]?) -> Void) {
        let panel = NSOpenPanel()
        panel.allowsMultipleSelection = parameters.allowsMultipleSelection
        panel.canChooseDirectories = parameters.allowsDirectories
        panel.beginSheetModal(for: window) { completionHandler($0 == .OK ? panel.urls : nil) }
    }

    func webView(_ webView: WKWebView, runJavaScriptAlertPanelWithMessage message: String,
                 initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping () -> Void) {
        ask(message, cancel: false) { _ in completionHandler() }
    }

    func webView(_ webView: WKWebView, runJavaScriptConfirmPanelWithMessage message: String,
                 initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping (Bool) -> Void) {
        ask(message, cancel: true, then: completionHandler)
    }

    func webView(_ webView: WKWebView, runJavaScriptTextInputPanelWithPrompt prompt: String, defaultText: String?,
                 initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping (String?) -> Void) {
        let field = NSTextField(string: defaultText ?? "")
        field.frame = NSRect(x: 0, y: 0, width: 260, height: 24)
        ask(prompt, cancel: true, field: field) { completionHandler($0 ? field.stringValue : nil) }
    }

    private func ask(_ text: String, cancel: Bool, field: NSTextField? = nil, then: @escaping (Bool) -> Void) {
        let alert = NSAlert()
        alert.messageText = "Medimine MHS"
        alert.informativeText = text
        alert.addButton(withTitle: "OK")
        if cancel { alert.addButton(withTitle: "Cancel") }
        alert.accessoryView = field
        alert.beginSheetModal(for: window) { then($0 == .alertFirstButtonReturn) }
    }
}

// MARK: - Downloads

extension MainWindow: WKDownloadDelegate {
    func download(_ download: WKDownload, decideDestinationUsing response: URLResponse, suggestedFilename: String,
                  completionHandler: @escaping (URL?) -> Void) {
        let folder = FileManager.default.urls(for: .downloadsDirectory, in: .userDomainMask)[0]
        let name = suggestedFilename as NSString
        var file = folder.appendingPathComponent(suggestedFilename)
        var copy = 2
        while FileManager.default.fileExists(atPath: file.path) {   // never replaces an earlier file
            let numbered = "\(name.deletingPathExtension) \(copy)"
            file = folder.appendingPathComponent(name.pathExtension.isEmpty ? numbered : "\(numbered).\(name.pathExtension)")
            copy += 1
        }
        downloads[ObjectIdentifier(download)] = file
        completionHandler(file)
    }

    func downloadDidFinish(_ download: WKDownload) {
        if let file = downloads.removeValue(forKey: ObjectIdentifier(download)) { saved.show(file) }
        if web.url != nil { showPage() }
    }

    func download(_ download: WKDownload, didFailWithError error: Error, resumeData: Data?) {
        downloads.removeValue(forKey: ObjectIdentifier(download))
        ask("The file could not be saved. \(error.localizedDescription)", cancel: false) { _ in }
    }
}

// MARK: - Toolbar

extension MainWindow: NSToolbarDelegate, NSToolbarItemValidation, NSMenuItemValidation {
    private static let buttons: [(name: String, symbol: String, action: Selector)] = [
        ("Back", "chevron.left", #selector(goBack)),
        ("Home", "house", #selector(goHome)),
        ("Refresh", "arrow.clockwise", #selector(refresh)),
        ("Print", "printer", #selector(printPage)),
    ]

    func toolbarAllowedItemIdentifiers(_ toolbar: NSToolbar) -> [NSToolbarItem.Identifier] {
        Self.buttons.map { NSToolbarItem.Identifier($0.name) }
    }

    func toolbarDefaultItemIdentifiers(_ toolbar: NSToolbar) -> [NSToolbarItem.Identifier] {
        toolbarAllowedItemIdentifiers(toolbar)
    }

    func toolbar(_ toolbar: NSToolbar, itemForItemIdentifier id: NSToolbarItem.Identifier,
                 willBeInsertedIntoToolbar flag: Bool) -> NSToolbarItem? {
        guard let button = Self.buttons.first(where: { $0.name == id.rawValue }) else { return nil }
        let item = NSToolbarItem(itemIdentifier: id)
        item.label = button.name
        item.toolTip = button.name
        item.image = NSImage(systemSymbolName: button.symbol, accessibilityDescription: button.name)
        item.isBordered = true
        item.target = self
        item.action = button.action
        return item
    }

    func validateToolbarItem(_ item: NSToolbarItem) -> Bool { allowed(item.action) }
    func validateMenuItem(_ item: NSMenuItem) -> Bool { allowed(item.action) }

    private func allowed(_ action: Selector?) -> Bool {
        if action == #selector(goBack) { return web.canGoBack }
        if action == #selector(printPage) { return !web.isHidden }
        return true
    }
}
