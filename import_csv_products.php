<?php
if ( ! defined( 'ABSPATH' ) ) exit;
if ( ! class_exists( 'WooCommerce' ) ) return;

if ( ! defined( 'WC_SPI_UPLOAD_DIR' ) ) define( 'WC_SPI_UPLOAD_DIR', WP_CONTENT_DIR . '/uploads/wc-price-stock-import' );
if ( ! defined( 'WC_SPI_LOG_FILE' ) )   define( 'WC_SPI_LOG_FILE', WC_SPI_UPLOAD_DIR . '/import.log' );
if ( ! defined( 'WC_SPI_MAX_SIZE' ) )   define( 'WC_SPI_MAX_SIZE', 15 * 1024 * 1024 );
if ( ! defined( 'WC_SPI_BATCH' ) )      define( 'WC_SPI_BATCH', 150 );

add_action( 'admin_init', 'wc_spi_init_dirs' );
function wc_spi_init_dirs() {
    if ( ! file_exists( WC_SPI_UPLOAD_DIR ) ) wp_mkdir_p( WC_SPI_UPLOAD_DIR );
    $ht = WC_SPI_UPLOAD_DIR . '/.htaccess';
    if ( ! file_exists( $ht ) ) file_put_contents( $ht, "Options -Indexes\nDeny from all" );
}

add_action( 'admin_menu', 'wc_spi_add_menu' );
function wc_spi_add_menu() {
    add_submenu_page( 'woocommerce', __( 'Импорт цен и остатков', 'textdomain' ), __( 'Импорт CSV', 'textdomain' ), 'manage_woocommerce', 'wc-spi-page', 'wc_spi_render_page' );
}

function wc_spi_render_page() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) return;
    $ajax_url  = admin_url( 'admin-ajax.php' );
    $nonce     = wp_create_nonce( 'wc_spi_nonce' );
    $dl_nonce  = wp_create_nonce( 'wc_spi_log' );
    $dl_url    = admin_url( "admin-ajax.php?action=wc_spi_download_log&_wpnonce={$dl_nonce}" );
    ?>
    <div class="wrap wc-spi-wrap">
        <h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
        <p class="description" style="margin-bottom:15px;">
            Формат CSV: <code>артикул;цена;остаток;статус</code><br>
            <small>Разделители: <code>,</code> <code>;</code> <code>Tab</code> | Кодировки: <code>UTF-8</code> <code>Windows-1251</code></small>
        </p>

        <div id="wc-spi-drop" style="border:2px dashed #c3c4c7;padding:50px 20px;text-align:center;background:#f6f7f7;cursor:pointer;border-radius:8px;transition:.2s">
            <p style="margin:0">📦 Перетащите CSV сюда или <span style="color:#2271b1;font-weight:600">кликните</span></p>
        </div>
        <input type="file" id="wc-spi-file" accept=".csv" style="display:none">

        <div id="wc-spi-progress" style="display:none;margin-top:20px">
            <div style="height:8px;background:#e5e7eb;border-radius:4px;overflow:hidden;margin:10px 0">
                <div id="wc-spi-bar" style="height:100%;background:#2271b1;width:0%;transition:width .3s"></div>
            </div>
            <div id="wc-spi-status" style="font-size:13px;color:#50575e;min-height:1.5em"></div>
        </div>
        <!-- Сюда JS вставит кнопку после импорта -->
        <div id="wc-spi-log-btn"></div>
    </div>

    <script>
        jQuery(function($){
            const cfg = {
                url: '<?php echo esc_js($ajax_url); ?>',
                nonce: '<?php echo esc_js($nonce); ?>',
                downloadUrl: '<?php echo esc_js($dl_url); ?>',
                batch: <?php echo WC_SPI_BATCH; ?>,
                i18n: { upload: '⏳ Загрузка...', process: '⚙️ Обработка:', done: '✅ Готово!', error: '❌ Ошибка:' }
            };
            const drop=$('#wc-spi-drop'), fileIn=$('#wc-spi-file'), prog=$('#wc-spi-progress'), bar=$('#wc-spi-bar'), stat=$('#wc-spi-status');
            let sess=null, total=0;

            drop.on('click', function(e){ e.preventDefault(); e.stopPropagation(); fileIn.click(); });
            drop.on('dragover dragenter', e=>{e.preventDefault();drop.css({borderColor:'#2271b1',background:'#f0f6fc'})});
            drop.on('dragleave drop', e=>{e.preventDefault();drop.css({borderColor:'#c3c4c7',background:'#f6f7f7'})});
            drop.on('drop', function(e){ e.preventDefault(); const f=e.originalEvent.dataTransfer.files[0]; if(f) start(f); });
            fileIn.on('change', function(e){ const f=e.target.files[0]; if(f) start(f); $(this).val(''); });

            function start(f){
                if(!f.name.toLowerCase().endsWith('.csv')){showStat(cfg.i18n.error+' Только .csv','#d63638');return}
                if(f.size>15728640){showStat(cfg.i18n.error+' Лимит 15МБ','#d63638');return}

                showStat(cfg.i18n.upload,'#2271b1'); prog.show(); bar.css('width','3%'); $('#wc-spi-log-btn').html('');

                const fd=new FormData();
                fd.append('action','wc_spi_upload'); fd.append('_wpnonce',cfg.nonce); fd.append('file',f);

                $.ajax({
                    url:cfg.url, type:'POST', data:fd, processData:false, contentType:false,
                    dataType:'json', timeout:120000,
                    success:r=>{
                        if(!r.success){ showStat(cfg.i18n.error + (typeof r.data==='string'?r.data:JSON.stringify(r.data)), '#d63638'); return; }
                        sess=r.data.session; total=r.data.total; runBatch(0);
                    },
                    error:(xhr)=>{
                        console.error('Server Response:', xhr.responseText);
                        showStat(cfg.i18n.error + ' Сервер вернул ошибку', '#d63638');
                    }
                });
            }

            function runBatch(off){
                showStat(`${cfg.i18n.process} ${Math.min(off+cfg.batch,total)} / ${total}`,'#50575e');
                $.ajax({
                    url:cfg.url, type:'POST', data:{action:'wc_spi_process', _wpnonce:cfg.nonce, session:sess, offset:off},
                    dataType:'json', timeout:120000,
                    success:r=>{
                        if(!r.success){ showStat(cfg.i18n.error + r.data, '#d63638'); clean(); return; }
                        bar.css('width', r.data.pct+'%');
                        if(!r.data.done) runBatch(r.data.next);
                        else {
                            showStat(`${cfg.i18n.done} ${r.data.sum}`, '#00a32a');
                            clean();
                            // 👇 КНОТКА ПОЯВЛЯЕТСЯ ТОЛЬКО ПОСЛЕ УСПЕШНОГО ЗАВЕРШЕНИЯ
                            $('#wc-spi-log-btn').html(`
                            <div style="margin-top:15px; padding:12px; background:#f6f7f7; border-radius:4px; display:inline-block;">
                                <a href="${cfg.downloadUrl}" class="button button-small" style="text-decoration:none">📥 Скачать import.log</a>
                            </div>
                        `);
                        }
                    },
                    error:(xhr)=>{
                        console.error('Batch Error:', xhr.responseText);
                        showStat(cfg.i18n.error + ' Ошибка батча', '#d63638'); clean();
                    }
                });
            }

            function clean(){ $.post(cfg.url, {action:'wc_spi_clean', _wpnonce:cfg.nonce, session:sess}); }
            function showStat(msg,color){ stat.text(msg).css('color',color); }
        });
    </script>
    <?php
}

add_action( 'wp_ajax_wc_spi_upload', 'wc_spi_ajax_upload' );
function wc_spi_ajax_upload() {
    if ( ! check_ajax_referer( 'wc_spi_nonce', '_wpnonce', false ) ) wp_send_json_error( 'Ошибка безопасности', 403 );
    if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( 'Недостаточно прав', 403 );
    if ( empty( $_FILES['file'] ) ) wp_send_json_error( 'Файл не выбран', 400 );

    $f = $_FILES['file'];
    if ( strtolower( pathinfo( $f['name'], PATHINFO_EXTENSION ) ) !== 'csv' ) wp_send_json_error( 'Только .csv', 400 );
    if ( $f['size'] > WC_SPI_MAX_SIZE ) wp_send_json_error( 'Лимит 15МБ', 400 );

    $path = WC_SPI_UPLOAD_DIR . '/' . wp_unique_filename( WC_SPI_UPLOAD_DIR, $f['name'] );
    if ( ! move_uploaded_file( $f['tmp_name'], $path ) ) wp_send_json_error( 'Ошибка сохранения', 500 );

    $del = wc_spi_detect_delimiter( $path );
    $result = wc_spi_parse( $path, $del );

    if ( $result === false ) {
        @unlink( $path );
        wp_send_json_error( 'Парсинг не удался: не найдены обязательные колонки (артикул, цена).', 422 );
    }
    if ( empty( $result['rows'] ) ) {
        @unlink( $path );
        wp_send_json_error( 'Файл пуст или содержит только заголовки без данных.', 422 );
    }
    if ( isset( $result['error'] ) ) {
        @unlink( $path );
        wp_send_json_error( $result['error'], 422 );
    }

    $sess = 'wc_spi_' . md5( $f['name'] . microtime() );
    set_transient( $sess, ['path'=>$path, 'rows'=>$result['rows'], 'total'=>count($result['rows']), 'stats'=>['u'=>0,'c'=>0,'e'=>0]], 3600 );

    wc_spi_log( "📥 Файл: {$f['name']} | Найдено строк: " . count($result['rows']) . " | Разделитель: {$del}" );
    wp_send_json_success( ['session'=>$sess, 'total'=>count($result['rows'])] );
}

add_action( 'wp_ajax_wc_spi_process', 'wc_spi_ajax_process' );
function wc_spi_ajax_process() {
    if ( ! check_ajax_referer( 'wc_spi_nonce', '_wpnonce', false ) ) wp_send_json_error( 'Ошибка безопасности', 403 );
    $sess = sanitize_key( $_POST['session'] ?? '' );
    $off  = (int)( $_POST['offset'] ?? 0 );
    $data = get_transient( $sess );
    if ( ! $data || ! isset( $data['rows'][ $off ] ) ) wp_send_json_error( 'Сессия истекла', 404 );

    $batch = array_slice( $data['rows'], $off, WC_SPI_BATCH );
    $cnt   = count( $batch );
    $st    = $data['stats'];

    @set_time_limit( 60 );
    wp_defer_term_counting( true );
    wp_suspend_cache_invalidation( true );
    ignore_user_abort( true );

    foreach ( $batch as $r ) {
        $pid = wc_get_product_id_by_sku( $r['sku'] );

        if ( $pid ) {
            $p = wc_get_product( $pid );
            if ( ! $p ) { $st['e']++; continue; }
            $st['u']++;
        } else {
            $p = new WC_Product_Simple();
            $p->set_name( 'Товар ' . $r['sku'] );
            $p->set_sku( $r['sku'] );
            $p->set_status( 'publish' );
            $st['c']++;
        }

        $price = wc_format_decimal( $r['price'] );
        if ( ! is_numeric( $price ) ) { $st['e']++; continue; }
        $p->set_regular_price( $price );
        $p->set_sale_price( '' );

        if ( $r['stock'] !== '' ) {
            $qty = wc_stock_amount( $r['stock'] );
            $p->set_manage_stock( true );
            $p->set_stock_quantity( $qty );
            $p->set_stock_status( $r['status'] ?: ( $qty > 0 ? 'instock' : 'outofstock' ) );
        } else {
            $p->set_manage_stock( false );
            $p->set_stock_status( $r['status'] ?: 'instock' );
        }

        $wp_statuses = ['publish', 'draft', 'pending', 'private', 'trash'];
        if ( in_array( strtolower($r['status']), $wp_statuses ) ) {
            $p->set_status( strtolower($r['status']) );
        }

        $save_res = $p->save();
        if ( is_wp_error( $save_res ) ) {
            error_log( "WC SPI Save Error [{$r['sku']}]: " . $save_res->get_error_message() );
            $st['e']++;
            if ($pid) $st['u']--; else $st['c']--;
        }
    }

    $new_off = $off + $cnt;
    $done    = $new_off >= $data['total'];
    $data['stats'] = $st;

    // Удаляем файл на сервере при завершении
    if ( $done ) {
        if ( ! empty( $data['path'] ) && file_exists( $data['path'] ) ) {
            @unlink( $data['path'] );
        }
        delete_transient( $sess );
    } else {
        set_transient( $sess, $data, 3600 );
    }

    wp_suspend_cache_invalidation( false );
    wp_defer_term_counting( false );
    if ( ($st['u'] + $st['c']) % 3 === 0 ) wp_cache_flush();

    $pct = round( ( $new_off / $data['total'] ) * 100, 1 );
    $summary = sprintf( '✅ Обновлено: %d | 🆕 Создано: %d | ⚠️ Ошибок: %d', $st['u'], $st['c'], $st['e'] );

    wp_send_json_success( [ 'pct' => $pct, 'next' => $new_off, 'done' => $done, 'sum' => $summary ] );
}

add_action( 'wp_ajax_wc_spi_clean', 'wc_spi_ajax_clean' );
function wc_spi_ajax_clean() {
    check_ajax_referer( 'wc_spi_nonce', '_wpnonce', false );
    $sess = sanitize_key( $_POST['session'] ?? '' );
    $d = get_transient( $sess );
    if ( $d && ! empty( $d['path'] ) ) @unlink( $d['path'] );
    delete_transient( $sess );
    wp_send_json_success();
}


function wc_spi_detect_delimiter( $path ) {
    $h = fopen( $path, 'rb' );
    if ( ! $h ) return ',';
    $line = fgets( $h, 4096 );
    fclose( $h );
    if ( ! $line ) return ',';
    $counts = [ ',' => substr_count( $line, ',' ), ';' => substr_count( $line, ';' ), "\t" => substr_count( $line, "\t" ) ];
    arsort( $counts );
    return key( $counts );
}

function wc_spi_parse( $path, $del ) {
    $h = fopen( $path, 'rb' );
    if ( ! $h ) return false;

    $raw_hdr = fgetcsv( $h, 0, $del );
    if ( ! $raw_hdr || count( $raw_hdr ) < 2 ) { fclose( $h ); return false; }

    $clean = function( $v ) {
        $v = trim( $v, " \t\n\r\0\x0B\"" );
        if ( substr( $v, 0, 3 ) === "\xEF\xBB\xBF" ) $v = substr( $v, 3 );
        return mb_strtolower( preg_replace( '/[\s\x{00A0}\-]+/u', '_', $v ), 'UTF-8' );
    };
    $headers = array_map( $clean, $raw_hdr );

    $find = function( $keywords ) use ( $headers ) {
        foreach ( $headers as $idx => $h ) foreach ( $keywords as $kw ) if ( strpos( $h, $kw ) !== false ) return $idx;
        return null;
    };

    $k_sku   = $find( [ 'артик', 'sku', 'id', 'код', 'арт', 'номер' ] );
    $k_price = $find( [ 'цен', 'price', 'стоим', 'сумм', 'руб', 'usd', 'eur' ] );
    $k_stock = $find( [ 'остат', 'stock', 'кол', 'qty', 'колич', 'avail', 'наличие' ] );
    $k_stat  = $find( [ 'статус', 'status', 'налич', 'back', 'публикац' ] );

    if ( $k_sku === null || $k_price === null ) {
        fclose( $h );
        return [ 'error' => 'Не найдены колонки: артикул, цена. Сервер видит заголовки: [' . implode( ', ', $headers ) . ']' ];
    }

    // Определяем кодировку по первой ячейке данных
    $enc = 'UTF-8';
    $test = fgetcsv( $h, 0, $del );
    if ( $test && isset( $test[ $k_sku ] ) ) {
        $cell = trim( $test[ $k_sku ] );
        if ( ! mb_check_encoding( $cell, 'UTF-8' ) && mb_check_encoding( $cell, 'Windows-1251' ) ) {
            $enc = 'Windows-1251';
        }
    }

    $conv = function( $v ) use ( $enc ) {
        $v = trim( $v );
        if ( substr( $v, 0, 3 ) === "\xEF\xBB\xBF" ) $v = substr( $v, 3 );
        return ( $enc !== 'UTF-8' && function_exists( 'mb_convert_encoding' ) ) ? mb_convert_encoding( $v, 'UTF-8', $enc ) : $v;
    };

    $rows = [];
    if ( $test ) {
        $row = wc_spi_build_row( $test, $k_sku, $k_price, $k_stock, $k_stat, $conv );
        if ( $row ) $rows[] = $row;
    }

    while ( ( $ln = fgetcsv( $h, 0, $del ) ) !== false ) {
        $row = wc_spi_build_row( $ln, $k_sku, $k_price, $k_stock, $k_stat, $conv );
        if ( $row ) $rows[] = $row;
    }

    fclose( $h );
    return [ 'rows' => $rows ];
}

function wc_spi_build_row( $ln, $k_sku, $k_price, $k_stock, $k_stat, $conv ) {
    if ( count( $ln ) <= max( $k_sku, $k_price ) ) return null;
    $sku   = $conv( $ln[ $k_sku ] ?? '' );
    $price = $conv( $ln[ $k_price ] ?? '' );
    if ( $sku === '' || $price === '' ) return null;

    return [
        'sku'    => $sku,
        'price'  => $price,
        'stock'  => ( $k_stock !== null && is_numeric( $ln[ $k_stock ] ?? '' ) ) ? $conv( $ln[ $k_stock ] ) : '',
        'status' => wc_spi_map_status( ( $k_stat !== null ) ? $conv( $ln[ $k_stat ] ) : '' )
    ];
}

function wc_spi_map_status( $raw ) {
    $raw = strtolower( trim( $raw ) );
    if ( $raw === '' ) return '';
    $map = [
        'instock' => 'instock', 'в наличии' => 'instock', '1' => 'instock', 'yes' => 'instock',
        'outofstock' => 'outofstock', 'нет в наличии' => 'outofstock', '0' => 'outofstock', 'no' => 'outofstock',
        'onbackorder' => 'onbackorder', 'под заказ' => 'onbackorder', 'backorder' => 'onbackorder'
    ];
    return $map[ $raw ] ?? ( in_array( $raw, ['publish','draft','pending','private','trash'] ) ? $raw : 'instock' );
}

function wc_spi_log( $msg ) {
    if ( ! file_exists( dirname( WC_SPI_LOG_FILE ) ) ) wp_mkdir_p( dirname( WC_SPI_LOG_FILE ) );
    $ts = current_time( 'Y-m-d H:i:s' );
    file_put_contents( WC_SPI_LOG_FILE, "[{$ts}] {$msg}\n", FILE_APPEND | LOCK_EX );
}


// ================== Кнопка скачать лог импорта ========================

add_action( 'admin_footer', function() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) return;
    $screen = get_current_screen();
    if ( ! $screen || $screen->id !== 'woocommerce_page_wc-spi-page' ) return;

    $log_file = WC_SPI_LOG_FILE;
    if ( ! file_exists( $log_file ) || filesize( $log_file ) === 0 ) return;

    $nonce = wp_create_nonce( 'wc_spi_log' );
    $url   = admin_url( 'admin-ajax.php?action=wc_spi_download_log&_wpnonce=' . $nonce );
    ?>
    <div id="wc-spi-log-btn" style="margin-top:15px; padding:10px; background:#f6f7f7; border-radius:4px; display:inline-block;">
        <a href="#" class="button button-small" style="text-decoration:none">📥 Скачать import.log</a>
    </div>
    <script>
        jQuery(function($){
            $('#wc-spi-log-btn a').on('click', function(e){
                e.preventDefault();
                var a = document.createElement('a');
                a.href = '<?php echo esc_js($url); ?>';
                a.download = 'wc_import_log_<?php echo date('Y-m-d'); ?>.txt';
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
            });
        });
    </script>
    <?php
});

add_action( 'wp_ajax_wc_spi_download_log', 'wc_spi_handle_log_download' );
function wc_spi_handle_log_download() {
    check_ajax_referer( 'wc_spi_log' );
    if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Нет прав' );

    $file = WC_SPI_LOG_FILE;
    if ( ! file_exists( $file ) ) wp_die( 'Лог пуст или не создан.' );

    // Очищаем буферы вывода, чтобы WP не добавил HTML в скачиваемый файл
    while ( ob_get_level() ) ob_end_clean();

    header( 'Content-Type: text/plain; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="wc_import_log_' . date( 'Y-m-d' ) . '.txt"' );
    header( 'Content-Length: ' . filesize( $file ) );
    header( 'Cache-Control: no-cache, must-revalidate' );

    readfile( $file );
    exit;
}