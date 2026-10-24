---
title: Stock basics
module: stock
screens: [d/item, d/warehouse, d/item_group, d/uom]
---

# Stock basics

## What a new company gets

- **Units of measure:** Piece, Box, Carton, Dozen, Pair, Set, Kg, Gram, Litre, Metre and Hour. Add your own under **Stock → Unit of Measure**. Tick **Whole Numbers Only** for units that can't be split (pieces, boxes).
- **Item groups:** *All Item Groups* with *Products*, *Services* and *Raw Materials*. Groups can hold other groups, for example *Electronics › Phones*.
- **Warehouses:** *All Warehouses* (a group), *Main Store* and *Goods In Transit*, each ending with the company's short code (for example *Main Store - ZT*).

## Items

**Stock → Item → New.**

- **ID (item code)** and **Item Name** are separate. Type the code yourself (for example *TV-55-SAM*), or set up a naming series under **Settings → Naming Series** so codes are numbered automatically (for example *ITEM-00001*). Codes are unique.
- **Item Name** can have a value in each language: click the translate button at the end of the field and type the Kurdish and Arabic names. An Arabic invoice prints the Arabic name, and searching in any language finds the item.
- **Stock Unit:** the unit stock is counted in, usually the smallest one you sell.
- **Other Units:** units you buy or sell in, with how many stock units each one holds. For example *Carton = 24* when a carton holds 24 pieces.
- **Barcodes:** an item can have several, separate from its code. Each barcode belongs to one item. Scanning or typing a barcode in any item field finds the item.
- **Keep Stock:** switch it off for services and other things you don't count, such as delivery.
- **Costing Method:** leave it empty to use the company's method, or choose FIFO or Moving Average for this item.

## Warehouses

Warehouses belong to a company and can be arranged in groups, for example *All Warehouses › Erbil › Erbil Warehouse*. Stock is kept in warehouses that are not groups. Link a warehouse to a **branch** to show where it is.

An **In Transit** warehouse holds goods on the road between two warehouses until the receiving side confirms they arrived.

## Company settings

Under **Setup → Company → Stock**:

- **Costing Method:** how stock is valued, FIFO (first in, first out) or moving average cost.
- **Allow Negative Stock:** off by default, so an issue or sale larger than the stock on hand is refused.
