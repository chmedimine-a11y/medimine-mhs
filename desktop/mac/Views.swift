import AppKit

private let teal = NSColor(srgbRed: 0x08 / 255, green: 0x7d / 255, blue: 0x75 / 255, alpha: 1)

/// Fills the window when there is no page to show.
final class NoticeView: NSView {
    private let title = NSTextField(labelWithString: "")
    private let text = NSTextField(wrappingLabelWithString: "")
    private let button = NSButton(title: "", target: nil, action: nil)
    private var action: (() -> Void)?

    init() {
        super.init(frame: .zero)
        title.font = .systemFont(ofSize: 22, weight: .semibold)
        text.font = .systemFont(ofSize: 14)
        text.textColor = .secondaryLabelColor
        text.alignment = .center
        text.preferredMaxLayoutWidth = 420
        button.bezelStyle = .rounded
        button.controlSize = .large
        button.bezelColor = teal
        button.keyEquivalent = "\r"
        button.target = self
        button.action = #selector(press)
        let column = NSStackView(views: [title, text, button])
        column.orientation = .vertical
        column.spacing = 16
        column.translatesAutoresizingMaskIntoConstraints = false
        addSubview(column)
        NSLayoutConstraint.activate([
            column.centerXAnchor.constraint(equalTo: centerXAnchor),
            column.centerYAnchor.constraint(equalTo: centerYAnchor),
            text.widthAnchor.constraint(lessThanOrEqualToConstant: 420),
        ])
        setContentHuggingPriority(.init(1), for: .vertical)
    }

    required init?(coder: NSCoder) { fatalError("not used") }

    func show(_ title: String, _ text: String, button: String?, action: (() -> Void)?) {
        self.title.stringValue = title
        self.text.stringValue = text
        self.text.isHidden = text.isEmpty
        self.button.title = button ?? ""
        self.button.isHidden = button == nil
        self.action = action
    }

    @objc private func press() { action?() }
}

/// A strip under the page that says where a downloaded file went.
final class SavedBar: NSStackView {
    private let label = NSTextField(labelWithString: "")
    private var file: URL?

    init() {
        super.init(frame: .zero)
        orientation = .horizontal
        spacing = 8
        distribution = .fill
        edgeInsets = NSEdgeInsets(top: 8, left: 16, bottom: 8, right: 16)
        label.lineBreakMode = .byTruncatingMiddle
        label.setContentHuggingPriority(.init(1), for: .horizontal)
        label.setContentCompressionResistancePriority(.defaultLow, for: .horizontal)
        addArrangedSubview(label)
        for (name, action) in [("Open", #selector(openFile)), ("Show in Finder", #selector(reveal)), ("Close", #selector(dismiss))] {
            addArrangedSubview(NSButton(title: name, target: self, action: action))
        }
        setHuggingPriority(.required, for: .vertical)
        isHidden = true
    }

    required init?(coder: NSCoder) { fatalError("not used") }

    func show(_ file: URL) {
        self.file = file
        label.stringValue = "Saved to Downloads: \(file.lastPathComponent)"
        isHidden = false
    }

    @objc private func openFile() { file.map { _ = NSWorkspace.shared.open($0) } }
    @objc private func reveal() { file.map { NSWorkspace.shared.activateFileViewerSelecting([$0]) } }
    @objc private func dismiss() { isHidden = true }
}
