package net.geckox.resto;

import android.Manifest;
import android.annotation.SuppressLint;
import android.app.PendingIntent;
import android.bluetooth.BluetoothAdapter;
import android.bluetooth.BluetoothDevice;
import android.bluetooth.BluetoothManager;
import android.bluetooth.BluetoothSocket;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.hardware.usb.UsbConstants;
import android.hardware.usb.UsbDevice;
import android.hardware.usb.UsbDeviceConnection;
import android.hardware.usb.UsbEndpoint;
import android.hardware.usb.UsbInterface;
import android.hardware.usb.UsbManager;
import android.os.Build;
import android.os.Bundle;
import android.os.CancellationSignal;
import android.os.ParcelFileDescriptor;
import android.print.PageRange;
import android.print.PrintAttributes;
import android.print.PrintDocumentAdapter;
import android.print.PrintDocumentInfo;
import android.print.PrintManager;
import android.util.Base64;
import androidx.core.content.ContextCompat;
import com.getcapacitor.JSArray;
import com.getcapacitor.JSObject;
import com.getcapacitor.PermissionState;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import com.getcapacitor.annotation.Permission;
import com.getcapacitor.annotation.PermissionCallback;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.OutputStream;
import java.net.InetSocketAddress;
import java.net.Socket;
import java.util.UUID;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/** Paper: an A4 page through the print window of the phone, and slips on small printers by Bluetooth, by the Wi-Fi of the shop (port 9100) and by USB. Nothing of it needs the internet. */
@CapacitorPlugin(name = "Printer", permissions = { @Permission(alias = "bluetooth", strings = { Manifest.permission.BLUETOOTH_CONNECT }) })
public class PrinterPlugin extends Plugin {

    /** The serial port every ESC/POS printer offers. */
    private static final UUID SERIAL = UUID.fromString("00001101-0000-1000-8000-00805F9B34FB");
    private final ExecutorService line = Executors.newSingleThreadExecutor();

    @PluginMethod
    public void print(PluginCall call) {
        String name = call.getString("name", "Memo");
        byte[] pdf = Base64.decode(call.getString("pdf", ""), Base64.DEFAULT);
        getActivity().runOnUiThread(() -> {
            PrintManager manager = (PrintManager) getActivity().getSystemService(Context.PRINT_SERVICE);
            manager.print(name, new Page(name, pdf), new PrintAttributes.Builder().setMediaSize(PrintAttributes.MediaSize.ISO_A4).build());
            call.resolve();
        });
    }

    /** A printer in the network of the shop. The kitchen gets its tickets this way also when the internet is down. */
    @PluginMethod
    public void net(PluginCall call) {
        String[] where = call.getString("address", "").split(":");
        byte[] bytes = Base64.decode(call.getString("bytes", ""), Base64.DEFAULT);
        if (!where[0].matches("[\\w.-]{1,80}")) {
            call.reject("প্রিন্টারের ঠিকানা ঠিক নেই।");
            return;
        }
        line.execute(() -> {
            try (Socket socket = new Socket()) {
                socket.connect(new InetSocketAddress(where[0], where.length > 1 ? Integer.parseInt(where[1]) : 9100), 4000);
                socket.setSoTimeout(4000);
                pour(bytes, socket.getOutputStream(), 4096, 5);
                socket.shutdownOutput();
                call.resolve();
            } catch (IOException | NumberFormatException e) {
                call.reject("প্রিন্টার সাড়া দেয়নি। ফোন দোকানের Wi-Fi-তে আছে কি না দেখুন।", e);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
                call.reject("প্রিন্ট থেমে গেছে।", e);
            }
        });
    }

    private static void pour(byte[] bytes, OutputStream out, int piece, int rest) throws IOException, InterruptedException {
        for (int at = 0; at < bytes.length; at += piece) {
            out.write(bytes, at, Math.min(piece, bytes.length - at));
            out.flush();
            Thread.sleep(rest);
        }
    }

    // ------------------------------------------------------------------ USB

    private UsbManager plugs() {
        return (UsbManager) getContext().getSystemService(Context.USB_SERVICE);
    }

    private static UsbInterface paper(UsbDevice device) {
        for (int i = 0; i < device.getInterfaceCount(); i++) {
            if (device.getInterface(i).getInterfaceClass() == UsbConstants.USB_CLASS_PRINTER) return device.getInterface(i);
        }
        return null;
    }

    @PluginMethod
    public void plugged(PluginCall call) {
        JSArray found = new JSArray();
        for (UsbDevice device : plugs().getDeviceList().values()) {
            if (paper(device) != null) found.put(new JSObject().put("name", device.getProductName() == null ? device.getDeviceName() : device.getProductName()).put("address", device.getVendorId() + ":" + device.getProductId()));
        }
        call.resolve(new JSObject().put("printers", found));
    }

    @PluginMethod
    public void usb(PluginCall call) {
        UsbDevice device = null;
        for (UsbDevice one : plugs().getDeviceList().values()) {
            if (paper(one) != null && (one.getVendorId() + ":" + one.getProductId()).equals(call.getString("address", ""))) device = one;
        }
        if (device == null) {
            call.reject("USB প্রিন্টার পাওয়া যায়নি। তার লাগানো আছে কি না দেখুন।");
            return;
        }
        if (plugs().hasPermission(device)) {
            feed(call, device);
            return;
        }
        String action = getContext().getPackageName() + ".USB";
        final UsbDevice chosen = device;
        BroadcastReceiver answer = new BroadcastReceiver() {
            @Override
            public void onReceive(Context context, Intent intent) {
                context.unregisterReceiver(this);
                if (plugs().hasPermission(chosen)) feed(call, chosen);
                else call.reject("USB প্রিন্টারের অনুমতি দিন।");
            }
        };
        ContextCompat.registerReceiver(getContext(), answer, new IntentFilter(action), ContextCompat.RECEIVER_NOT_EXPORTED);
        int flags = Build.VERSION.SDK_INT >= Build.VERSION_CODES.S ? PendingIntent.FLAG_MUTABLE : 0;
        plugs().requestPermission(device, PendingIntent.getBroadcast(getContext(), 0, new Intent(action).setPackage(getContext().getPackageName()), flags));
    }

    private void feed(PluginCall call, UsbDevice device) {
        byte[] bytes = Base64.decode(call.getString("bytes", ""), Base64.DEFAULT);
        line.execute(() -> {
            UsbInterface part = paper(device);
            UsbEndpoint in = null;
            for (int i = 0; i < part.getEndpointCount(); i++) {
                UsbEndpoint e = part.getEndpoint(i);
                if (e.getType() == UsbConstants.USB_ENDPOINT_XFER_BULK && e.getDirection() == UsbConstants.USB_DIR_OUT) in = e;
            }
            UsbDeviceConnection open = plugs().openDevice(device);
            boolean good = open != null && in != null && open.claimInterface(part, true);
            for (int at = 0; good && at < bytes.length; at += 4096) {
                int size = Math.min(4096, bytes.length - at);
                good = open.bulkTransfer(in, bytes, at, size, 5000) == size;
            }
            if (open != null) {
                open.releaseInterface(part);
                open.close();
            }
            if (good) call.resolve();
            else call.reject("USB প্রিন্টার সাড়া দেয়নি।");
        });
    }

    // ------------------------------------------------------------------ Bluetooth

    @PluginMethod
    public void printers(PluginCall call) {
        if (allowed()) list(call);
        else requestPermissionForAlias("bluetooth", call, "mayList");
    }

    @PermissionCallback
    private void mayList(PluginCall call) {
        if (allowed()) list(call);
        else call.reject("Bluetooth-এর অনুমতি দিন।");
    }

    @PluginMethod
    public void send(PluginCall call) {
        if (allowed()) write(call);
        else requestPermissionForAlias("bluetooth", call, "maySend");
    }

    @PermissionCallback
    private void maySend(PluginCall call) {
        if (allowed()) write(call);
        else call.reject("Bluetooth-এর অনুমতি দিন।");
    }

    private boolean allowed() {
        return Build.VERSION.SDK_INT < Build.VERSION_CODES.S || getPermissionState("bluetooth") == PermissionState.GRANTED;
    }

    private BluetoothAdapter radio() {
        BluetoothAdapter radio = ((BluetoothManager) getContext().getSystemService(Context.BLUETOOTH_SERVICE)).getAdapter();
        return radio != null && radio.isEnabled() ? radio : null;
    }

    @SuppressLint("MissingPermission")
    private void list(PluginCall call) {
        BluetoothAdapter radio = radio();
        if (radio == null) {
            call.reject("ফোনের Bluetooth চালু করুন।");
            return;
        }
        JSArray found = new JSArray();
        for (BluetoothDevice device : radio.getBondedDevices()) {
            found.put(new JSObject().put("name", device.getName() == null ? device.getAddress() : device.getName()).put("address", device.getAddress()));
        }
        call.resolve(new JSObject().put("printers", found));
    }

    @SuppressLint("MissingPermission")
    private void write(PluginCall call) {
        BluetoothAdapter radio = radio();
        String address = call.getString("address", "");
        if (radio == null || !BluetoothAdapter.checkBluetoothAddress(address)) {
            call.reject(radio == null ? "ফোনের Bluetooth চালু করুন।" : "সেটিংস থেকে প্রিন্টার বাছুন।");
            return;
        }
        byte[] bytes = Base64.decode(call.getString("bytes", ""), Base64.DEFAULT);
        line.execute(() -> {
            try (BluetoothSocket socket = radio.getRemoteDevice(address).createRfcommSocketToServiceRecord(SERIAL)) {
                socket.connect();
                OutputStream out = socket.getOutputStream();
                // The memory of these printers is small: a long slip goes in pieces.
                pour(bytes, out, 1024, 25);
                // The last lines are lost when the line is cut while it still prints.
                Thread.sleep(600);
                call.resolve();
            } catch (IOException e) {
                call.reject("প্রিন্টার সাড়া দেয়নি। চালু আছে কি না দেখুন।", e);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
                call.reject("প্রিন্ট থেমে গেছে।", e);
            }
        });
    }

    @Override
    protected void handleOnDestroy() {
        line.shutdown();
        super.handleOnDestroy();
    }

    /** A PDF that is ready, for the print window. */
    private static class Page extends PrintDocumentAdapter {

        private final String name;
        private final byte[] pdf;

        Page(String name, byte[] pdf) {
            this.name = name;
            this.pdf = pdf;
        }

        @Override
        public void onLayout(PrintAttributes before, PrintAttributes after, CancellationSignal cancel, LayoutResultCallback done, Bundle extras) {
            if (cancel.isCanceled()) done.onLayoutCancelled();
            else done.onLayoutFinished(new PrintDocumentInfo.Builder(name + ".pdf").setContentType(PrintDocumentInfo.CONTENT_TYPE_DOCUMENT).build(), !after.equals(before));
        }

        @Override
        public void onWrite(PageRange[] pages, ParcelFileDescriptor to, CancellationSignal cancel, WriteResultCallback done) {
            try (FileOutputStream out = new FileOutputStream(to.getFileDescriptor())) {
                out.write(pdf);
                done.onWriteFinished(new PageRange[] { PageRange.ALL_PAGES });
            } catch (IOException e) {
                done.onWriteFailed(e.getMessage());
            }
        }
    }
}
