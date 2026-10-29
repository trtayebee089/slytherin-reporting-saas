export default defineAppConfig({
  ui: {
    // `brand` is the accent scale defined in assets/css/main.css
    colors: {
      primary: 'brand',
      neutral: 'slate',
      success: 'emerald',
      error: 'red',
      warning: 'amber',
      info: 'sky',
    },
    // Tab bars scroll sideways on small screens instead of truncating labels
    tabs: {
      slots: {
        list: 'overflow-x-auto overflow-y-hidden',
        trigger: 'shrink-0',
      },
    },
  },
})
