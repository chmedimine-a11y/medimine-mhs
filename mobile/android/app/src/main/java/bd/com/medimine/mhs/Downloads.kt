package bd.com.medimine.mhs

import android.app.Activity
import android.app.AlertDialog
import android.content.ActivityNotFoundException
import android.content.ClipData
import android.content.ContentValues
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.Environment
import android.provider.MediaStore
import android.webkit.CookieManager
import android.webkit.MimeTypeMap
import android.webkit.URLUtil
import android.widget.Toast
import androidx.core.content.FileProvider
import java.io.File
import java.io.IOException
import java.io.InputStream
import java.net.HttpURLConnection
import java.net.URL
import java.util.concurrent.Executors

/** Saves receipts, reports and prescriptions to the phone, using the signed-in session. */
class Downloads(private val activity: Activity) {
    private val worker = Executors.newSingleThreadExecutor()

    /** The session cookie goes with the request, so [url] must be an MHS address. Redirects are not followed. */
    fun save(url: String, userAgent: String) {
        say("Downloading…")
        worker.execute {
            try {
                val connection = URL(url).openConnection() as HttpURLConnection
                try {
                    connection.instanceFollowRedirects = false
                    connection.connectTimeout = 20_000
                    connection.readTimeout = 60_000
                    connection.setRequestProperty("User-Agent", userAgent)
                    CookieManager.getInstance().getCookie(url)?.let { connection.setRequestProperty("Cookie", it) }
                    val code = connection.responseCode
                    if (code in 300..399 || code == 401 || code == 403) {
                        say("Please sign in again, then retry the download.")
                        return@execute
                    }
                    if (code != 200) throw IOException("HTTP $code")
                    val type = connection.contentType.orEmpty().substringBefore(';').trim()
                    val given = connection.getHeaderField("Content-Disposition")
                        ?.let { Regex("filename=\"?([^\";]+)").find(it)?.groupValues?.get(1)?.trim() }
                    val name = given ?: URLUtil.guessFileName(url, null, type.ifBlank { null })
                    connection.inputStream.use { store(name, type, it) }
                } finally {
                    connection.disconnect()
                }
            } catch (e: Exception) {
                say("The file could not be saved. Check the internet connection and try again.")
            }
        }
    }

    fun stop() { worker.shutdown() }

    private fun say(message: String) = activity.runOnUiThread {
        if (!activity.isDestroyed) Toast.makeText(activity, message, Toast.LENGTH_LONG).show()
    }

    private fun store(rawName: String, type: String, input: InputStream) {
        val name = rawName.replace(Regex("[\\\\/:*?\"<>|\\p{Cntrl}]"), "_").takeLast(120).ifBlank { "MHS-file" }
        val mime = MimeTypeMap.getSingleton()
            .getMimeTypeFromExtension(name.substringAfterLast('.', "").lowercase())
            ?: type.ifBlank { "application/octet-stream" }
        val uri: Uri
        if (Build.VERSION.SDK_INT >= 29) {
            val resolver = activity.contentResolver
            uri = resolver.insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, ContentValues().apply {
                put(MediaStore.Downloads.DISPLAY_NAME, name)
                put(MediaStore.Downloads.MIME_TYPE, mime)
                put(MediaStore.Downloads.IS_PENDING, 1)
            }) ?: throw IOException("No Downloads folder")
            try {
                resolver.openOutputStream(uri)!!.use { input.copyTo(it) }
            } catch (e: Exception) {
                resolver.delete(uri, null, null)
                throw e
            }
            resolver.update(uri, ContentValues().apply { put(MediaStore.Downloads.IS_PENDING, 0) }, null, null)
        } else {
            // Older phones would need a storage permission, so keep the file with the app; Open and Share still work.
            val file = File(activity.getExternalFilesDir(Environment.DIRECTORY_DOWNLOADS), name)
            file.outputStream().use { input.copyTo(it) }
            uri = FileProvider.getUriForFile(activity, "${activity.packageName}.files", file)
        }
        activity.runOnUiThread { offer(name, mime, uri) }
    }

    private fun offer(name: String, mime: String, uri: Uri) {
        if (activity.isFinishing || activity.isDestroyed) return
        AlertDialog.Builder(activity)
            .setTitle("File saved")
            .setMessage(if (Build.VERSION.SDK_INT >= 29) "$name is in your Downloads folder." else name)
            .setPositiveButton("Open") { _, _ -> launch(Intent(Intent.ACTION_VIEW).setDataAndType(uri, mime)) }
            .setNeutralButton("Share") { _, _ ->
                val send = Intent(Intent.ACTION_SEND).setType(mime).putExtra(Intent.EXTRA_STREAM, uri)
                send.clipData = ClipData.newRawUri(name, uri)
                launch(Intent.createChooser(send.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION), name))
            }
            .setNegativeButton("Close", null)
            .show()
    }

    private fun launch(intent: Intent) = try {
        activity.startActivity(intent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION))
    } catch (e: ActivityNotFoundException) {
        say("No app on this phone can open this file.")
    }
}
