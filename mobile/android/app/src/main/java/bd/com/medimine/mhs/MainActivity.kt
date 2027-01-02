package bd.com.medimine.mhs

import android.annotation.SuppressLint
import android.content.ActivityNotFoundException
import android.content.Intent
import android.content.res.ColorStateList
import android.graphics.Bitmap
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.graphics.drawable.RippleDrawable
import android.net.ConnectivityManager
import android.net.Network
import android.net.Uri
import android.net.http.SslError
import android.os.Build
import android.os.Bundle
import android.print.PrintAttributes
import android.print.PrintManager
import android.provider.MediaStore
import android.view.Gravity
import android.view.View
import android.view.ViewGroup.LayoutParams.MATCH_PARENT
import android.view.ViewGroup.LayoutParams.WRAP_CONTENT
import android.webkit.CookieManager
import android.webkit.RenderProcessGoneDetail
import android.webkit.SslErrorHandler
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceError
import android.webkit.WebResourceRequest
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.Button
import android.widget.FrameLayout
import android.widget.ImageButton
import android.widget.LinearLayout
import android.widget.ProgressBar
import android.widget.TextView
import android.widget.Toast
import androidx.activity.ComponentActivity
import androidx.activity.OnBackPressedCallback
import androidx.activity.result.contract.ActivityResultContracts
import androidx.core.content.FileProvider
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import java.io.File

/** One screen: a slim bar above the live MHS site. */
class MainActivity : ComponentActivity() {
    private val site = Uri.parse(BuildConfig.SITE_URL + "/")
    private val downloads = Downloads(this)
    private lateinit var web: WebView
    private lateinit var body: FrameLayout
    private lateinit var progress: ProgressBar
    private lateinit var notice: LinearLayout
    private lateinit var noticeTitle: TextView
    private lateinit var noticeText: TextView
    private lateinit var print: ImageButton
    private var lastAddress = site.toString()
    private var offline = false
    private var retried = false
    private var chosenFiles: ValueCallback<Array<Uri>>? = null
    private var photo: Uri? = null

    private val pickFiles = registerForActivityResult(ActivityResultContracts.StartActivityForResult()) { result ->
        val files = when {
            result.resultCode != RESULT_OK -> null
            result.data?.data != null -> arrayOf(result.data!!.data!!)
            else -> photo?.let { arrayOf(it) }
        }
        chosenFiles?.onReceiveValue(files)
        chosenFiles = null
    }

    /** When the phone is back online, a page that could not be reached opens by itself. */
    private val network = object : ConnectivityManager.NetworkCallback() {
        override fun onAvailable(network: Network) = runOnUiThread { if (offline && !isDestroyed) refetch() }
    }

    override fun onCreate(state: Bundle?) {
        super.onCreate(null) // Pages reload from the site, so there is no view state worth restoring.
        WebView.setWebContentsDebuggingEnabled(BuildConfig.DEBUG)
        // Patient details must not stay readable in the list of recent apps.
        if (Build.VERSION.SDK_INT >= 33) setRecentsScreenshotEnabled(false)
        buildScreen()
        addWeb()
        onBackPressedDispatcher.addCallback(this, object : OnBackPressedCallback(true) {
            override fun handleOnBackPressed() = goBack()
        })
        getSystemService(ConnectivityManager::class.java).registerDefaultNetworkCallback(network)
        web.loadUrl(lastAddress)
    }

    override fun onStop() { CookieManager.getInstance().flush(); super.onStop() }

    override fun onDestroy() {
        getSystemService(ConnectivityManager::class.java).unregisterNetworkCallback(network)
        web.destroy()
        downloads.stop()
        super.onDestroy()
    }

    /** The workspace keeps no browser history, so Back first closes its form, then returns to its first section. */
    private fun goBack() {
        if (notice.visibility == View.VISIBLE) { moveTaskToBack(true); return }
        web.evaluateJavascript(BACK_IN_WORKSPACE) { answer ->
            when {
                isDestroyed || answer == "\"handled\"" -> Unit
                answer != "\"top\"" && web.canGoBack() -> web.goBack()
                else -> moveTaskToBack(true)
            }
        }
    }

    private fun refetch() {
        if (notice.visibility == View.VISIBLE) web.loadUrl(lastAddress) else web.reload()
    }

    private fun isOurs(uri: Uri) = uri.scheme == site.scheme && uri.host == site.host && uri.port == site.port

    private fun openOutside(uri: Uri) {
        if (uri.scheme !in setOf("http", "https", "tel", "mailto")) return
        try {
            startActivity(Intent(if (uri.scheme == "tel") Intent.ACTION_DIAL else Intent.ACTION_VIEW, uri))
        } catch (e: ActivityNotFoundException) {
            Toast.makeText(this, "No app on this phone can open this link.", Toast.LENGTH_LONG).show()
        }
    }

    private fun printPage() {
        val name = web.title?.ifBlank { null } ?: getString(R.string.app_name)
        getSystemService(PrintManager::class.java)
            .print(name, web.createPrintDocumentAdapter(name), PrintAttributes.Builder().build())
    }

    private fun showNotice(title: String, text: String) {
        noticeTitle.text = title
        noticeText.text = text
        notice.visibility = View.VISIBLE
        web.visibility = View.INVISIBLE
        progress.visibility = View.GONE
        print.isEnabled = false
        print.alpha = 0.5f
    }

    // ---------------------------------------------------------------- web page

    @SuppressLint("SetJavaScriptEnabled")
    private fun addWeb() {
        web = WebView(this)
        web.settings.apply {
            javaScriptEnabled = true
            domStorageEnabled = true
            allowFileAccess = false
            allowContentAccess = false
            mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW
            builtInZoomControls = true
            displayZoomControls = false
        }
        web.webViewClient = PageClient()
        web.webChromeClient = PageChrome()
        web.setDownloadListener { url, agent, _, _, _ ->
            val uri = Uri.parse(url)
            if (isOurs(uri)) downloads.save(url, agent) else openOutside(uri)
        }
        body.addView(web, 0, FrameLayout.LayoutParams(MATCH_PARENT, MATCH_PARENT))
    }

    private inner class PageClient : WebViewClient() {
        private var failed = false

        override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
            val uri = request.url
            if (!request.isForMainFrame || isOurs(uri) || uri.scheme == "about" || uri.scheme == "blob") return false
            // Only MHS itself is shown here. Everything else belongs in the phone's own apps.
            if (request.hasGesture()) openOutside(uri)
            return true
        }

        override fun onPageStarted(view: WebView, url: String, icon: Bitmap?) {
            failed = false
            if (isOurs(Uri.parse(url))) lastAddress = url
        }

        override fun onPageFinished(view: WebView, url: String) {
            if (failed) return
            offline = false
            retried = false
            notice.visibility = View.GONE
            web.visibility = View.VISIBLE
            print.isEnabled = true
            print.alpha = 1f
        }

        override fun onReceivedError(view: WebView, request: WebResourceRequest, error: WebResourceError) {
            if (!request.isForMainFrame) return
            failed = true
            offline = true
            if (!retried) {
                // One quiet retry covers a short drop, and a phone that is still joining its network.
                retried = true
                view.postDelayed({ if (offline && view === web && !isDestroyed) refetch() }, 1500)
            }
            showNotice("MHS can't be reached", "Check this phone's internet connection, then try again.")
        }

        override fun onReceivedSslError(view: WebView, handler: SslErrorHandler, error: SslError) {
            handler.cancel()
            failed = true
            showNotice("The connection is not private", "Check this phone's date and time, or try another internet connection.")
        }

        override fun onRenderProcessGone(view: WebView, detail: RenderProcessGoneDetail): Boolean {
            body.removeView(view)
            view.destroy()
            addWeb()
            showNotice("This page stopped working", "Anything not yet saved may need to be typed again.")
            return true
        }
    }

    private inner class PageChrome : WebChromeClient() {
        override fun onProgressChanged(view: WebView, value: Int) {
            progress.progress = value
            progress.visibility = if (value < 100) View.VISIBLE else View.GONE
        }

        override fun onShowFileChooser(view: WebView, callback: ValueCallback<Array<Uri>>, params: FileChooserParams): Boolean {
            chosenFiles?.onReceiveValue(null)
            chosenFiles = callback
            val types = params.acceptTypes.flatMap { it.split(',') }.map { it.trim() }.filter { '/' in it }
            val pick = Intent(Intent.ACTION_GET_CONTENT).addCategory(Intent.CATEGORY_OPENABLE).setType("*/*")
            if (types.isNotEmpty()) pick.putExtra(Intent.EXTRA_MIME_TYPES, types.toTypedArray())
            val chooser = Intent.createChooser(pick, "Choose a file")
            photo = null
            if (types.isEmpty() || types.any { it == "*/*" || it.startsWith("image/") }) {
                val folder = File(cacheDir, "photos").apply { mkdirs() }
                folder.listFiles()?.forEach { if (System.currentTimeMillis() - it.lastModified() > 86_400_000) it.delete() }
                photo = FileProvider.getUriForFile(this@MainActivity, "$packageName.files",
                    File(folder, "photo-${System.currentTimeMillis()}.jpg"))
                chooser.putExtra(Intent.EXTRA_INITIAL_INTENTS, arrayOf(
                    Intent(MediaStore.ACTION_IMAGE_CAPTURE).putExtra(MediaStore.EXTRA_OUTPUT, photo)
                        .addFlags(Intent.FLAG_GRANT_WRITE_URI_PERMISSION or Intent.FLAG_GRANT_READ_URI_PERMISSION)))
            }
            pickFiles.launch(chooser)
            return true
        }
    }

    // ---------------------------------------------------------------- screen

    private fun buildScreen() {
        val teal = getColor(R.color.teal)
        val root = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setBackgroundColor(teal) }
        print = iconButton(R.drawable.ic_print, "Print") { printPage() }
        root.addView(LinearLayout(this).apply {
            gravity = Gravity.CENTER_VERTICAL
            addView(TextView(context).apply {
                text = getString(R.string.app_name)
                textSize = 17f
                maxLines = 1
                setTextColor(Color.WHITE)
                typeface = Typeface.DEFAULT_BOLD
                setPadding(dp(16), 0, 0, 0)
            }, LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f))
            addView(iconButton(R.drawable.ic_home, "Home") { web.loadUrl(site.toString()) })
            addView(iconButton(R.drawable.ic_refresh, "Refresh") { refetch() })
            addView(print)
        }, LinearLayout.LayoutParams(MATCH_PARENT, dp(48)))

        body = FrameLayout(this).apply { setBackgroundColor(Color.WHITE) }
        notice = buildNotice()
        progress = ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal).apply { max = 100 }
        body.addView(notice, FrameLayout.LayoutParams(MATCH_PARENT, MATCH_PARENT))
        body.addView(progress, FrameLayout.LayoutParams(MATCH_PARENT, dp(4), Gravity.TOP))
        root.addView(body, LinearLayout.LayoutParams(MATCH_PARENT, 0, 1f))
        setContentView(root)

        WindowCompat.setDecorFitsSystemWindows(window, false)
        WindowCompat.getInsetsController(window, root).apply {
            isAppearanceLightStatusBars = false
            isAppearanceLightNavigationBars = false
        }
        ViewCompat.setOnApplyWindowInsetsListener(root) { view, insets ->
            val edge = insets.getInsets(WindowInsetsCompat.Type.systemBars() or
                WindowInsetsCompat.Type.displayCutout() or WindowInsetsCompat.Type.ime())
            view.setPadding(edge.left, edge.top, edge.right, edge.bottom)
            WindowInsetsCompat.CONSUMED
        }
    }

    private fun buildNotice() = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL
        gravity = Gravity.CENTER
        visibility = View.GONE
        setBackgroundColor(Color.WHITE)
        setPadding(dp(32), dp(16), dp(32), dp(16))
        fun line(size: Float, color: Int) = TextView(context).apply {
            textSize = size; gravity = Gravity.CENTER; setTextColor(getColor(color))
        }
        noticeTitle = line(20f, R.color.ink).apply { typeface = Typeface.DEFAULT_BOLD }
        noticeText = line(15f, R.color.muted).apply { setPadding(0, dp(8), 0, dp(20)) }
        addView(noticeTitle)
        addView(noticeText)
        addView(Button(context).apply {
            text = "Try again"
            isAllCaps = false
            textSize = 16f
            setTextColor(Color.WHITE)
            backgroundTintList = ColorStateList.valueOf(getColor(R.color.teal))
            setPadding(dp(28), 0, dp(28), 0)
            setOnClickListener { refetch() }
        }, LinearLayout.LayoutParams(WRAP_CONTENT, dp(56)))
    }

    private fun iconButton(icon: Int, label: String, onClick: () -> Unit) = ImageButton(this).apply {
        setImageResource(icon)
        background = RippleDrawable(ColorStateList.valueOf(0x40FFFFFF), null,
            GradientDrawable().apply { shape = GradientDrawable.OVAL; setColor(Color.WHITE) })
        contentDescription = label
        minimumWidth = dp(48)
        minimumHeight = dp(48)
        setOnClickListener { onClick() }
    }

    private fun dp(value: Int) = (value * resources.displayMetrics.density).toInt()

    private companion object {
        const val BACK_IN_WORKSPACE = """(function () {
            var form = document.querySelector('dialog[open]');
            if (form) { form.close(); return 'handled'; }
            var sections = document.querySelectorAll('#mhs-nav [data-nav]');
            if (!sections.length) return '';
            if (sections[0].classList.contains('active')) return 'top';
            sections[0].click();
            return 'handled';
        })()"""
    }
}
