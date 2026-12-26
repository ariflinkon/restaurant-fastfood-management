import type { CapacitorConfig } from '@capacitor/cli'

/**
 * The phone app: the same pages as the website, kept inside the app, with the API of the server in .env.app.
 * The id is also in config/resto.php of the server, and can never change once the app is in a store.
 */
const config: CapacitorConfig = {
  appId: 'net.geckox.resto',
  appName: 'রেস্টুরেন্ট ও ফাস্টফুড',
  webDir: 'dist-app',
  backgroundColor: '#F5F5F5',
  plugins: {
    // The app hides it when it knows what to show.
    SplashScreen: { launchAutoHide: false, backgroundColor: '#C62A1B' },
    SystemBars: { insetsHandling: 'native', initialViewportFitValueHint: 'cover', style: 'DARK' },
  },
}
export default config
