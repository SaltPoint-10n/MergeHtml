// メニューデータ
var menuData = [];
var menuDataBar = [];
var menuDataIndex = 0;
var currentMenuBar = 0;
var menuHtml = "";
var menuWidth = 0;
var showGroupID = "";
var showBarIndex = 0;
var clickIndex = -1;

//======================================================================
// バー単位の ID 解決ヘルパー
function getBarPrefix(barIndex) {
	return barIndex ? ("b" + barIndex + "_") : "";
}

function getBarSelectedId(barIndex) {
	return barIndex ? ("menubar_group_id_" + barIndex) : "menubar_group_id";
}

function getMenuBoxId(barIndex) {
	return barIndex ? ("menu_item_box_" + barIndex) : "menu_item";
}

function resolveBarIndex(index, barIndex) {
	if (typeof barIndex === "number") {
		return barIndex;
	}
	return menuDataBar[index] || 0;
}

//======================================================================
// 現在のメニューデータ登録対象バーを設定
function setMenuBar(barIndex) {
	currentMenuBar = barIndex || 0;
}

//======================================================================
// メニューマウスオーバーイベント
function menuMouseOver(index, ev, barIndex) {
//	document.getElementById("debug").innerHTML = "menuMouseOver[" + index + "]";

	var groupid = menuData[index][2];	// グループＩＤ
	var option = menuData[index][4];	// オプション
	var b = resolveBarIndex(index, barIndex);

//	document.getElementById("debug").innerHTML = "groupid[" + groupid + "] option[" + option + "] showGroupID[" + showGroupID + "]";


	// メニューアイテムクローズ
	if( showGroupID != "" && (showGroupID != groupid || showBarIndex != b) ){
		if( 0 <= clickIndex ){
			setMenuButton(clickIndex, false, showBarIndex);
		}
		closeMenu();
	}

	// 色変更
	setMenuButton(index, true, b);
}

//======================================================================
// 指定要素がメニューボタン（groupid の _1/_2/_3）またはその子要素か判定
function isInsideMenuButton(groupid, target, barIndex) {
	if (!groupid || !target) return false;
	var prefix = getBarPrefix(barIndex || 0);
	var suffixes = ["_1", "_2", "_3"];
	for (var i = 0; i < suffixes.length; i++) {
		var el = document.getElementById(prefix + groupid + suffixes[i]);
		if (el && (el === target || el.contains(target))) {
			return true;
		}
	}
	return false;
}

//======================================================================
// マウス移動先が開いているメニューボックス内または該当メニューボタン内か判定
function isInsideOpenMenu(ev, barIndex) {
	var e = ev || window.event;
	var b = (typeof barIndex === "number") ? barIndex : showBarIndex;
	var box = document.getElementById(getMenuBoxId(b));
	if (!e || !box) return false;
	var related = e.relatedTarget || e.toElement;
	if (related) {
		if (box === related || box.contains(related)) {
			return true;
		}
		if (isInsideMenuButton(showGroupID, related, b)) {
			return true;
		}
		return false;
	}
	// relatedTarget が取れない場合はビューポート座標でメニューボックス矩形内か判定
	if (typeof e.clientX === "number" && typeof e.clientY === "number" && box.getBoundingClientRect) {
		var r = box.getBoundingClientRect();
		return e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom;
	}
	return false;
}

//======================================================================
// メニューマウスアウトオーバーイベント
function menuMouseOut(index, ev, barIndex) {
//	document.getElementById("debug").innerHTML = "menuMouseOut[" + index + "]";

	var b = resolveBarIndex(index, barIndex);

	// メニューを開いている状態で、移動先がメニューボックス内または同一ボタン内なら閉じない
	if( showGroupID != "" && showBarIndex === b ){
		if( isInsideOpenMenu(ev, b) ){
			return;
		}
		setMenuButton(index, false, b);
		closeMenu();
		return;
	}

	// 色変更
	setMenuButton(index, false, b);
}

//======================================================================
// メニュークリックイベント
function menuClick(index, barIndex) {
//	document.getElementById("debug").innerHTML = "menuClick[" + index + "]";

	var groupid = menuData[index][2];	// グループＩＤ
	var option = menuData[index][4];	// オプション
	var b = resolveBarIndex(index, barIndex);

	if( showGroupID != "" && showBarIndex !== b ){
		if( 0 <= clickIndex ){
			setMenuButton(clickIndex, false, showBarIndex);
		}
		closeMenu();
	}

	clickIndex = index;

	// ボタンの場合
	if((option & 1) == 0){
//		document.location = menuData[index][6];
		setLocation(menuData[index][6], menuData[index][7]);
		return;
	}

	// メニュー表示
	showMenu(groupid, b);
}

//======================================================================
// メニューボタン設定
function setMenuButton(index, status, barIndex){
	var classname = "menu";

	var groupid = menuData[index][2];	// グループＩＤ
	var option = menuData[index][4];	// オプション
	var b = resolveBarIndex(index, barIndex);
	var prefix = getBarPrefix(b);

	if( status ){
		classname = "menu_active";
	}else{
		var selectedEl = document.getElementById(getBarSelectedId(b));
		if( selectedEl && groupid == selectedEl.value){
			classname = "menu_select";
		}
	}

	if( 0 < (option & 1)){
		var el1 = document.getElementById( prefix + groupid + "_1");
		var el2 = document.getElementById( prefix + groupid + "_2");
		if( el1 ) el1.className = classname;
		if( el2 ) el2.className = classname;
	}else{
		var el3 = document.getElementById( prefix + groupid + "_3");
		if( el3 ) el3.className = classname;
	}
}

//======================================================================
// メニューデータ設定
function setMenuData(level, parent, groupid, caption, option, width, url, target){
	menuData[menuDataIndex] = new Array(8);

	menuData[menuDataIndex][0] = level;
	menuData[menuDataIndex][1] = parent;
	menuData[menuDataIndex][2] = groupid;
	menuData[menuDataIndex][3] = caption;
	menuData[menuDataIndex][4] = option;
	menuData[menuDataIndex][5] = width;
	menuData[menuDataIndex][6] = url;
	menuData[menuDataIndex][7] = target;
	menuDataBar[menuDataIndex] = currentMenuBar;

	menuDataIndex++;
}

//======================================================================
// メニュー表示
function showMenu(groupid, barIndex){
	var b = (typeof barIndex === "number") ? barIndex : 0;

	// 共有変数初期化
	showGroupID = groupid;
	showBarIndex = b;
	menuHtml = "";
	menuWidth = 0;

	// 表示位置取得（メニューバーの高さに合わせてバーの直下に隙間なく表示）
	var element = document.getElementById( getBarPrefix(b) + groupid + "_1");
	if (!element) return;
	var top  = getObjectTop(element) + element.offsetHeight;
	var left = getObjectLeft(element);

	// メニューアイテム追加
	addMenuItem(groupid, 0, b);

	// メニュー表示
	var menubox = document.getElementById(getMenuBoxId(b));
	if (!menubox) return;
	menubox.style.left = left + "px";
	menubox.style.top = top + "px"
	// 余白と文字間隔を広げた分だけ幅を加算して折り返しを防ぐ
	menubox.style.width = (Number(menuWidth) + 36) + "px"

	// メニューアイテムを設定
	menubox.innerHTML = "<TABLE class=\"menu_item\">" + menuHtml + "</TABLE>";
	menubox.style.visibility = "visible";
}

//======================================================================
// メニュークローズ
function closeMenu(){
	if( showGroupID != ""){
		showGroupID = "";
		clickIndex = -1;
		var menubox = document.getElementById(getMenuBoxId(showBarIndex));
		if( menubox ){
			menubox.style.visibility = "hidden";
		}
	}
}

//======================================================================
// メニューアイテム追加
function addMenuItem(groupid, p, barIndex){
	// 設定ミスによる無限ループを防ぐ
	if( 100 < p )
		return;

	var b = (typeof barIndex === "number") ? barIndex : showBarIndex;
	var i;
	for( i=0 ; i<menuDataIndex ; i++ ){
		if( menuDataBar[i] !== b ){
			continue;
		}
		if( groupid == menuData[i][1] ){
			// メニューテーブル設定
			menuHtml +=
				"<TR><TD id=\"menu_item_" + i + "\"" +
				" onMouseOver=\"menuItemMouseOver('" + i + "')\"" +
				" onMouseOut=\"menuItemMouseOut('" + i + "')\"" +
				" onClick=\"menuItemClick('" + i + "')\"" +
				" class=\"menu_item\" style=\"background-position:" + (6+p) + "px center;" +
				"padding-left:" + (20 + p) + "px;\">" + 
				menuData[i][3] + "</TD></TR>\n";

			// メニュー幅
			if( menuWidth < menuData[i][5] )
				menuWidth = menuData[i][5];

			// 次の階層を設定
			if( menuData[i][2] != ""){
				addMenuItem(menuData[i][2], p + 5, b);
			}
		}
	}
}

//======================================================================
// メニューＢＯＸアイテムマウスアウトイベント
function menuBoxMouseOver(ev, barIndex) {
//	document.getElementById("debug").innerHTML = "menuBoxMouseOver";

	var b = (typeof barIndex === "number") ? barIndex : showBarIndex;
	if( showGroupID == "" || showBarIndex !== b ){
		return;
	}

	// メニューボックス内（子セル間の移動を含む）または開いているボタン内への移動は閉じない
	if( isInsideOpenMenu(ev, b) ){
		if( 0 <= clickIndex ){
			setMenuButton(clickIndex, true, b);
		}
		return;
	}

	// メニューボックスの外に出た場合のみ閉じる
	if( 0 <= clickIndex ){
		setMenuButton(clickIndex, false, b);
	}
	closeMenu();
}

//======================================================================
// メニューアイテムマウスオーバーイベント
function menuItemMouseOver(index) {
//	document.getElementById("debug").innertHTML = "menuItemMouseOver[" + index + "]";

	document.getElementById("menu_item_" + index).className = "menu_item_select";
}

//======================================================================
// メニューマウスアウトオーバーイベント
function menuItemMouseOut(index) {
//	document.getElementById("debug").innerHTML = "menuItemMouseOut[" + index + "]";

	document.getElementById("menu_item_" + index).className = "menu_item";
}

//======================================================================
// メニュークリックイベント
function menuItemClick(index) {
//	document.getElementById("debug").innerHTML = "menuItemClick[" + index + "]";

//	document.location = menuData[index][6];
		setLocation(menuData[index][6], menuData[index][7]);
}

//======================================================================
// オブジェクトレフト位置取得
function getObjectLeft(oj){
	var px = 0;
	while(oj){
		px += oj.offsetLeft;
		oj = oj.offsetParent;
	}
	return px;
}

//======================================================================
// オブジェクトトップ位置取得
function getObjectTop(oj){
	var px = 0;
	while(oj){
		px += oj.offsetTop;
		oj = oj.offsetParent;
	}
	return px;
}

//======================================================================
// ロケーション設定
function setLocation(url, target){

	if( target == ""){
		target = "_self";
	}

	if( target == "_blank" ){
		window.open(url, target, "noopener,noreferrer");
	}else if( target == "_self" ){
		document.location = url;
	}else if( target == "_top" ){
		window.top.location = url;
	}else if( target == "_parent" ){
		parent.location = url;
	}else{
		window.open(url, target);
	}
}

//======================================================================
// レスポンシブ: ハンバーガーメニュー（ダイアログ）・エクスパンダー開閉制御
(function () {
	if (typeof document === "undefined" || !document.addEventListener) return;

	function syncDialogBodyLock() {
		if (!document.body || !document.body.classList) return;
		var hasOpenDialog = document.querySelector(".mgh-menu-wrap.mgh-is-open .mgh-hamburger-panel") !== null;
		document.body.classList.toggle("mgh-dialog-open", hasOpenDialog);
	}

	function setHamburgerOpen(hbWrap, isOpen) {
		if (!hbWrap) return;
		hbWrap.classList.toggle("mgh-is-open", isOpen);
		var toggleBtn = hbWrap.querySelector("[data-mgh-hamburger-toggle]");
		if (toggleBtn) {
			toggleBtn.setAttribute("aria-expanded", isOpen ? "true" : "false");
		}
		syncDialogBodyLock();
		if (isOpen) {
			var closeBtn = hbWrap.querySelector(".mgh-hamburger-close");
			if (closeBtn && closeBtn.focus) closeBtn.focus();
		} else if (toggleBtn && toggleBtn.focus) {
			toggleBtn.focus();
		}
	}

	document.addEventListener("click", function (ev) {
		var target = ev.target;
		if (!target || !target.closest) return;

		var hbClose = target.closest("[data-mgh-hamburger-close]");
		if (hbClose) {
			var closeWrap = hbClose.closest(".mgh-menu-wrap");
			if (closeWrap) {
				setHamburgerOpen(closeWrap, false);
			}
			return;
		}

		if (target.classList && target.classList.contains("mgh-hamburger-panel")) {
			var panelWrap = target.closest(".mgh-menu-wrap");
			if (panelWrap) {
				setHamburgerOpen(panelWrap, false);
			}
			return;
		}

		var hbLink = target.closest(".mgh-hamburger-panel a");
		if (hbLink) {
			var linkWrap = hbLink.closest(".mgh-menu-wrap");
			if (linkWrap) {
				setHamburgerOpen(linkWrap, false);
			}
			return;
		}

		var hbBtn = target.closest("[data-mgh-hamburger-toggle]");
		if (hbBtn) {
			var hbWrap = hbBtn.closest(".mgh-menu-wrap");
			if (hbWrap) {
				var hbOpen = !hbWrap.classList.contains("mgh-is-open");
				setHamburgerOpen(hbWrap, hbOpen);
			}
			return;
		}

		var expBtn = target.closest("[data-mgh-expander-toggle]");
		if (expBtn) {
			var expWrap = expBtn.closest(".mgh-menu-wrap");
			if (expWrap) {
				var expOpen = expWrap.classList.toggle("mgh-is-open");
				expBtn.setAttribute("aria-expanded", expOpen ? "true" : "false");
			}
			return;
		}

		var searchToggle = target.closest("[data-mgh-search-toggle]");
		if (searchToggle) {
			var searchWrap = searchToggle.closest(".mgh-search-wrap");
			if (searchWrap) {
				var sOpen = searchWrap.classList.toggle("mgh-is-open");
				searchToggle.setAttribute("aria-expanded", sOpen ? "true" : "false");
				if (sOpen) {
					var input = searchWrap.querySelector("input[type='search'], input[type='text']");
					if (input && input.focus) input.focus();
				}
			}
		}
	});

	document.addEventListener("keydown", function (ev) {
		if (ev.key !== "Escape" && ev.key !== "Esc") return;
		var openMenus = document.querySelectorAll(".mgh-menu-wrap.mgh-is-open");
		for (var i = 0; i < openMenus.length; i++) {
			if (openMenus[i].querySelector(".mgh-hamburger-panel")) {
				setHamburgerOpen(openMenus[i], false);
			}
		}
	});
})();
