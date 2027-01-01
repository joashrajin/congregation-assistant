package za.org.congregationassistant.ui.screens

import android.annotation.SuppressLint
import androidx.camera.core.CameraSelector
import androidx.camera.core.ImageAnalysis
import androidx.camera.core.ImageProxy
import androidx.camera.core.Preview
import androidx.camera.lifecycle.ProcessCameraProvider
import androidx.camera.view.PreviewView
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.compose.ui.window.Dialog
import androidx.core.content.ContextCompat
import androidx.lifecycle.compose.LocalLifecycleOwner
import za.org.congregationassistant.ui.theme.Dimens
import java.util.concurrent.Executors
import java.util.concurrent.atomic.AtomicBoolean

@Composable
fun QrScannerDialog(
    onResult: (String) -> Unit,
    onError: (String) -> Unit,
    onDismiss: () -> Unit,
) {
    Dialog(
        onDismissRequest = onDismiss,
        properties = secureDialogProperties(usePlatformDefaultWidth = false),
    ) {
        SecureDialogWindow()
        QrScannerDialogContent(onDismiss = onDismiss) {
            CameraPreview(
                onResult = onResult,
                onError = onError,
                modifier = Modifier
                    .matchParentSize()
                    .clipToBounds()
                    .semantics { contentDescription = "Camera view for the pairing QR code" },
            )
        }
    }
}

@Composable
internal fun QrScannerDialogContent(
    onDismiss: () -> Unit,
    cameraPreview: @Composable BoxScope.() -> Unit,
) {
    Surface(
        modifier = Modifier.fillMaxWidth(0.94f).heightIn(max = 720.dp),
        shape = MaterialTheme.shapes.extraLarge,
        tonalElevation = 8.dp,
    ) {
        Column(
            modifier = Modifier
                .padding(Dimens.cardPaddingLarge)
                .verticalScroll(rememberScrollState()),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
        ) {
            Text(
                "Scan the pairing code",
                style = MaterialTheme.typography.titleLarge,
                modifier = Modifier.semantics { heading() },
            )
            Text("Hold the phone steady with the whole QR code inside the camera view.")
            Box(
                modifier = Modifier
                    .fillMaxWidth()
                    .height(260.dp)
                    .clip(MaterialTheme.shapes.medium)
                    .clipToBounds(),
                content = cameraPreview,
            )
            Text(
                "Camera frames are processed on this phone. They are not saved or sent to a scanning service.",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
            Button(
                onClick = onDismiss,
                modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
            ) {
                Text("Cancel scanning")
            }
        }
    }
}

@SuppressLint("MissingPermission") // PairingScreen opens this only after a granted runtime permission.
@Composable
private fun CameraPreview(
    onResult: (String) -> Unit,
    onError: (String) -> Unit,
    modifier: Modifier = Modifier,
) {
    val context = LocalContext.current
    val lifecycleOwner = LocalLifecycleOwner.current
    val previewView = remember {
        PreviewView(context).apply {
            implementationMode = PreviewView.ImplementationMode.COMPATIBLE
            scaleType = PreviewView.ScaleType.FILL_CENTER
            contentDescription = "Camera view for the pairing QR code"
        }
    }
    val providerFuture = remember { ProcessCameraProvider.getInstance(context) }
    val analysisExecutor = remember(lifecycleOwner) { Executors.newSingleThreadExecutor() }
    val disposed = remember(lifecycleOwner) { AtomicBoolean(false) }
    val mainExecutor = remember(context) { ContextCompat.getMainExecutor(context) }

    DisposableEffect(lifecycleOwner) {
        providerFuture.addListener(
            {
                if (disposed.get()) return@addListener
                try {
                    val provider = providerFuture.get()
                    val preview = Preview.Builder().build().also {
                        it.surfaceProvider = previewView.surfaceProvider
                    }
                    val analysis = ImageAnalysis.Builder()
                        .setBackpressureStrategy(ImageAnalysis.STRATEGY_KEEP_ONLY_LATEST)
                        .build()
                        .also {
                            it.setAnalyzer(
                                analysisExecutor,
                                QrAnalyzer(
                                    onResult = { result -> if (!disposed.get()) onResult(result) },
                                    mainExecutor = mainExecutor,
                                ),
                            )
                        }
                    provider.unbindAll()
                    provider.bindToLifecycle(
                        lifecycleOwner,
                        CameraSelector.DEFAULT_BACK_CAMERA,
                        preview,
                        analysis,
                    )
                } catch (_: Exception) {
                    if (!disposed.get()) {
                        onError("The camera could not be opened. Enter the server and code manually instead.")
                    }
                }
            },
            mainExecutor,
        )
        onDispose {
            disposed.set(true)
            if (providerFuture.isDone) {
                try {
                    providerFuture.get().unbindAll()
                } catch (_: Throwable) {
                    // Best-effort camera teardown on dispose.
                }
            }
            analysisExecutor.shutdownNow()
        }
    }

    AndroidView(factory = { previewView }, modifier = modifier)
}

private class QrAnalyzer(
    private val onResult: (String) -> Unit,
    private val mainExecutor: java.util.concurrent.Executor,
) : ImageAnalysis.Analyzer {
    private val delivered = AtomicBoolean(false)
    private val decoder = QrCodeDecoder()

    override fun analyze(image: ImageProxy) {
        if (delivered.get()) {
            image.close()
            return
        }
        try {
            val frame = image.rotatedLuminance()
            val result = decoder.decode(frame.bytes, frame.width, frame.height)
            if (result != null && delivered.compareAndSet(false, true)) {
                mainExecutor.execute { onResult(result) }
            }
        } catch (_: Exception) {
            // A device-specific malformed frame is discarded; the next frame
            // remains available because analysis uses KEEP_ONLY_LATEST.
        } finally {
            image.close()
        }
    }
}

internal data class LuminanceFrame(val bytes: ByteArray, val width: Int, val height: Int)

private fun ImageProxy.rotatedLuminance(): LuminanceFrame {
    val plane = planes[0]
    val buffer = plane.buffer.duplicate()
    val start = buffer.position()
    val source = ByteArray(width * height)
    if (plane.pixelStride == 1) {
        for (y in 0 until height) {
            buffer.position(start + y * plane.rowStride)
            buffer.get(source, y * width, width)
        }
    } else {
        for (y in 0 until height) {
            val rowStart = start + y * plane.rowStride
            for (x in 0 until width) {
                source[y * width + x] = buffer.get(rowStart + x * plane.pixelStride)
            }
        }
    }
    return rotateLuminance(source, width, height, imageInfo.rotationDegrees)
}

internal fun rotateLuminance(source: ByteArray, width: Int, height: Int, rotationDegrees: Int): LuminanceFrame {
    require(source.size == width * height)
    return when (rotationDegrees) {
        90 -> {
            val rotated = ByteArray(source.size)
            for (y in 0 until height) for (x in 0 until width) {
                rotated[x * height + (height - 1 - y)] = source[y * width + x]
            }
            LuminanceFrame(rotated, height, width)
        }
        180 -> {
            val rotated = ByteArray(source.size)
            for (index in source.indices) rotated[source.lastIndex - index] = source[index]
            LuminanceFrame(rotated, width, height)
        }
        270 -> {
            val rotated = ByteArray(source.size)
            for (y in 0 until height) for (x in 0 until width) {
                rotated[(width - 1 - x) * height + y] = source[y * width + x]
            }
            LuminanceFrame(rotated, height, width)
        }
        else -> LuminanceFrame(source, width, height)
    }
}
