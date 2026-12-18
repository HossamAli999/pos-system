const mix = require('laravel-mix');

/*
 |--------------------------------------------------------------------------
 | Mix Asset Management
 |--------------------------------------------------------------------------
 |
 | Mix provides a clean, fluent API for defining some Webpack build steps
 | for your Laravel application. By default, we are compiling the Sass
 | file for the application as well as bundling up all the JS files.
 |
 */

const webpack = require('webpack');

// moment ships ~130 locales; keep only the languages the app offers
// (config/constants.php 'langs'; English is built in).
mix.webpackConfig({
    plugins: [
        new webpack.ContextReplacementPlugin(/moment[\/\\]locale$/, /^\.\/ar$/),
    ],
});

mix.js('resources/js/app.js', 'public/js/init.js')
    .sass('resources/sass/app.scss', 'public/css/init.css')
    .combine([
      'public/js/init.js',
        'resources/plugins/AdminLTE/plugins/pace/pace.min.js',
    	'resources/plugins/jquery-ui/jquery-ui.min.js',
    	'resources/plugins/bootstrap/js/bootstrap.min.js',
    	'resources/plugins/AdminLTE/plugins/select2/select2.full.min.js',
    	'resources/plugins/AdminLTE/plugins/datepicker/bootstrap-datepicker.min.js',
    	'resources/plugins/AdminLTE/plugins/DataTables/datatables.nopdf.min.js',
    	'resources/plugins/jquery-validation-1.16.0/dist/jquery.validate.min.js',
    	'resources/plugins/jquery-validation-1.16.0/dist/additional-methods.min.js',
    	'resources/plugins/toastr/toastr.min.js',
    	'resources/plugins/bootstrap-fileinput/fileinput.min.js',
    	'resources/plugins/accounting.min.js',
    	'resources/plugins/bootstrap-datetimepicker/bootstrap-datetimepicker.min.js',
    	'resources/plugins/AdminLTE/plugins/daterangepicker/daterangepicker.js',
    	'resources/plugins/mousetrap/mousetrap.min.js',
    	'resources/plugins/sweetalert/sweetalert.min.js',
    	'resources/plugins/printThis.js',
    	'resources/plugins/AdminLTE/js/AdminLTE-app.js',
    	'resources/plugins/calculator/calculator.js',
    	'resources/plugins/dropzone/dropzone.js',
    	'resources/plugins/jquery.steps/jquery.steps.min.js',
        'resources/plugins/bootstrap-colorpicker/bootstrap-colorpicker.min.js',
        'resources/plugins/decimal.min.js',
        'resources/plugins/jKanban/jKanbanBoard.js',
        'node_modules/onscan.js/onscan.min.js',
        'resources/plugins/jquery.top_scrollbar.js'
	], 'public/js/vendor.js')
  .combine([
    'public/css/init.css',
		'resources/plugins/AdminLTE/plugins/pace/pace.css',
		'resources/plugins/jquery-ui/jquery-ui.min.css',
		'resources/plugins/bootstrap/css/bootstrap.min.css',
		'resources/plugins/ionicons/css/ionicons.min.css',
		'resources/plugins/AdminLTE/plugins/select2/select2.min.css',
		'resources/plugins/AdminLTE/css/AdminLTE.min.css',
		'resources/plugins/AdminLTE/plugins/datepicker/bootstrap-datepicker.min.css',
		'resources/plugins/AdminLTE/plugins/DataTables/datatables.min.css',
		'resources/plugins/toastr/toastr.min.css',
		'resources/plugins/bootstrap-fileinput/fileinput.min.css',
		'resources/plugins/AdminLTE/css/skins/_all-skins.min.css',
		'resources/plugins/AdminLTE/plugins/daterangepicker/daterangepicker.css',
		'resources/plugins/calculator/calculator.css',
		'resources/plugins/bootstrap-datetimepicker/bootstrap-datetimepicker.min.css',
		'resources/plugins/dropzone/dropzone.min.css',
		'resources/plugins/jquery.steps/jquery.steps.css',
        'resources/plugins/custom.css',
        'resources/plugins/fullcalendar/fullcalendar.min.css',
        'resources/plugins/bootstrap-colorpicker/bootstrap-colorpicker.min.css',
        'resources/plugins/jKanban/jKanbanBoard.css',
        'resources/plugins/css-toggle-switch/toggle-switch.css'
	], 'public/css/vendor.css')
    // calendar pages only (home/calendar, restaurant/booking): ~400KB that
    // every other page skipped downloading
    .combine([
        'resources/plugins/fullcalendar/fullcalendar.min.js',
        'resources/plugins/fullcalendar/locale/ar.js'
    ], 'public/js/fullcalendar.js')
    // TinyMCE loads on demand (see resources/js/bootstrap.js); the name must
    // match TinyMCE's own /tinymce(.min)?.js/ so it finds skins/ and icons/ here
    .combine([
        'node_modules/tinymce/tinymce.min.js',
        'node_modules/tinymce/themes/silver/theme.min.js',
        'node_modules/tinymce/plugins/paste/plugin.min.js',
        'node_modules/tinymce/plugins/link/plugin.min.js',
        'node_modules/tinymce/plugins/advlist/plugin.min.js',
        'node_modules/tinymce/plugins/autolink/plugin.min.js',
        'node_modules/tinymce/plugins/image/plugin.min.js',
        'node_modules/tinymce/plugins/lists/plugin.min.js',
        'node_modules/tinymce/plugins/charmap/plugin.min.js',
        'node_modules/tinymce/plugins/print/plugin.min.js',
        'node_modules/tinymce/plugins/preview/plugin.min.js',
        'node_modules/tinymce/plugins/hr/plugin.min.js',
        'node_modules/tinymce/plugins/anchor/plugin.min.js',
        'node_modules/tinymce/plugins/pagebreak/plugin.min.js',
        'node_modules/tinymce/plugins/searchreplace/plugin.min.js',
        'node_modules/tinymce/plugins/wordcount/plugin.min.js',
        'node_modules/tinymce/plugins/visualblocks/plugin.min.js',
        'node_modules/tinymce/plugins/visualchars/plugin.min.js',
        'node_modules/tinymce/plugins/code/plugin.min.js',
        'node_modules/tinymce/plugins/fullscreen/plugin.min.js',
        'node_modules/tinymce/plugins/insertdatetime/plugin.min.js',
        'node_modules/tinymce/plugins/media/plugin.min.js',
        'node_modules/tinymce/plugins/nonbreaking/plugin.min.js',
        'node_modules/tinymce/plugins/table/plugin.min.js',
        'node_modules/tinymce/plugins/template/plugin.min.js',
        'node_modules/tinymce/plugins/help/plugin.min.js',
    ], 'public/js/tinymce.js')
    .combine([
        'resources/plugins/AdminLTE/css/AdminLTE.rtl.min.css',
        'resources/plugins/bootstrap/css/bootstrap.rtl.min.css'
    ], 'public/css/rtl.css')
    // pdfmake (+ its fonts) loads only when a table is exported to PDF
    .copy('resources/plugins/AdminLTE/plugins/DataTables/pdfmake-0.1.32/pdfmake.min.js', 'public/js/pdfmake/')
    .copy('resources/plugins/AdminLTE/plugins/DataTables/pdfmake-0.1.32/vfs_fonts.js', 'public/js/pdfmake/')
    .copy('public/css/init.css', 'public/css/app.css')
    .copy('resources/plugins/bootstrap/fonts/glyphicons-halflings-regular.woff2', 'public/fonts/')
    .copy('resources/plugins/bootstrap/fonts/glyphicons-halflings-regular.woff', 'public/fonts/')
    .copy('resources/plugins/bootstrap/fonts/glyphicons-halflings-regular.ttf', 'public/fonts/')
    .copy('resources/plugins/ionicons/fonts/ionicons.ttf', 'public/fonts/ionicons.ttf')
    .copyDirectory('node_modules/tinymce/skins/', 'public/js/skins/')
    .copyDirectory('node_modules/tinymce/icons/', 'public/js/icons/')
    .setResourceRoot('../');
