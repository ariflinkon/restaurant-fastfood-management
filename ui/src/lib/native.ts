import { registerPlugin } from '@capacitor/core'

/** Everything that only a phone can do. On a website these say no, or do what a browser can. */
type Printers = { printers: { name: string; address: string }[] }
const printer = registerPlugin<{ print(o: { name: string; pdf: string }): Promise<void>; printers(): Promise<Printers>; plugged(): Promise<Printers>; send(o: { address: string; bytes: string }): Promise<void>; net(o: { address: string; bytes: string }): Promise<void>; usb(o: { address: string; bytes: string }): Promise<void> }>('Printer')
const b64 = (bytes: Uint8Array) => { let s = ''; for (let i = 0; i < bytes.length; i += 0x8000) s += String.fromCharCode(...bytes.subarray(i, i + 0x8000)); return btoa(s) }
const save = (blob: Blob, name: string) => { const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 30000) }

export const native = {
  async secret(key: string, value?: string | null): Promise<string | null> {
    const { SecureStorage } = await import('@aparajita/capacitor-secure-storage')
    if (value === undefined) return SecureStorage.getItem(key)
    if (value === null) await SecureStorage.removeItem(key); else await SecureStorage.setItem(key, value)
    return value
  },
  async finger(why: string): Promise<boolean> {
    if (!__APP__) return false
    const { BiometricAuth } = await import('@aparajita/capacitor-biometric-auth')
    try { await BiometricAuth.authenticate({ reason: why, androidTitle: why, allowDeviceCredential: false }); return true } catch { return false }
  },
  async hasFinger(): Promise<boolean> {
    if (!__APP__) return false
    const { BiometricAuth } = await import('@aparajita/capacitor-biometric-auth')
    return (await BiometricAuth.checkBiometry()).isAvailable
  },
  /** The slip goes straight to a small printer. */
  async slip(kind: 'lan' | 'bluetooth' | 'usb', address: string, bytes: Uint8Array) { const o = { address, bytes: b64(bytes) }; await (kind === 'lan' ? printer.net(o) : kind === 'usb' ? printer.usb(o) : printer.send(o)) },
  async printers(kind: 'bluetooth' | 'usb') { return (await (kind === 'usb' ? printer.plugged() : printer.printers())).printers },
  async printPdf(name: string, pdf: Uint8Array) { await printer.print({ name, pdf: b64(pdf) }) },
  /** A file: the share sheet on a phone, a download in a browser. */
  async give(blob: Blob, name: string, text?: string): Promise<void> {
    if (__APP__) {
      const [{ Filesystem, Directory }, { Share }] = await Promise.all([import('@capacitor/filesystem'), import('@capacitor/share')])
      const { uri } = await Filesystem.writeFile({ path: name, data: b64(new Uint8Array(await blob.arrayBuffer())), directory: Directory.Cache })
      await Share.share({ title: name, text, files: [uri] }).catch(() => {})
      return
    }
    const file = new File([blob], name, { type: blob.type })
    if (matchMedia('(pointer: coarse)').matches && navigator.canShare?.({ files: [file] })) { await navigator.share({ files: [file], text }).catch(() => {}); return }
    save(blob, name)
  },
  async open(url: string) { if (__APP__ && url.startsWith('http')) { const { Browser } = await import('@capacitor/browser'); await Browser.open({ url }) } else if (url.startsWith('http')) window.open(url, '_blank', 'noopener'); else location.href = url },
}
const long = (phone: string) => `88${phone.replace(/\D/g, '').replace(/^88(?=01)/, '')}`
/** The own WhatsApp or SMS app of the person opens with the text in it; nothing is sent by itself. */
export const whatsapp = (phone: string | null | undefined, text: string) => native.open(`https://wa.me/${phone ? long(phone) : ''}?text=${encodeURIComponent(text)}`)
export const sms = (phone: string | null | undefined, text: string) => native.open(`sms:${phone ?? ''}?body=${encodeURIComponent(text)}`)
