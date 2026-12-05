<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\BackofficeStatus;
use App\Mcp\Tools\ListBids;
use App\Mcp\Tools\ListInboundMails;
use App\Mcp\Tools\ListJobRuns;
use App\Mcp\Tools\ListLinkReport;
use App\Mcp\Tools\ListOdooReport;
use App\Mcp\Tools\ListOpenTasks;
use App\Mcp\Tools\ListPriceLists;
use App\Mcp\Tools\ListQuotes;
use App\Mcp\Tools\ReadInboundMail;
use App\Mcp\Tools\SearchProducts;
use App\Mcp\Tools\SearchSupplierItems;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Makkelijkpresenteren Backoffice')]
#[Version('0.6.0')]
#[Instructions(<<<'TXT'
    Backoffice of the webshop makkelijkpresenteren.nl (AV equipment: displays, projectors,
    video conferencing). The backoffice is the source of truth for products, prices, stock and
    enrichment; WooCommerce follows. Products are matched on EAN.

    Concepts:
    - Job runs: every background action (supplier import, enrichment, shop sync) with status and log.
    - Products: what the webshop sells, linked to WooCommerce, with webshop price, lowest purchase
      price, margin and availability (search-products). The backoffice pushes price and availability
      to the shop; a change made directly in WooCommerce becomes a sync-conflict task.
    - Link report: every WooCommerce product and whether it links on EAN (no EAN, EAN suggested,
      duplicate) (list-link-report).
    - Supplier items: the full catalogues of the distributors with purchase price, stock and
      availability per EAN (search-supplier-items).
    - Tasks: everything that needs a decision (sync conflict, failed run, no match, price deviation,
      approval). Start with backoffice-status for an overview.
    - Mailbox (Postvak): mail to the shared inkoop mailbox, such as bid confirmations (Sales Quote) and
      range lists of manufacturers (list-inbound-mails, read-inbound-mail; spreadsheets show their rows).
    - Price lists: lists of manufacturers and distributors; range lists define a brand's current range,
      with notes such as "EOL" (list-price-lists).
    - Bids: special purchase prices per end customer, bid requests and kick-back (list-bids).
    - Odoo: the Odoo products of Pro-Vision, read each night and linked on barcode, and the Odoo
      report of products to clean up (list-odoo-report). Nothing is written to Odoo yet.
    - Quotes: quotes to business customers with the discount as a shop coupon (list-quotes).
    All tools only read. Changes are made in the backoffice screens, with a person's approval.

    Rules: you act as your own agent user and every change is logged under your name. Actions with
    consequences (publishing prices, purchase orders, emails to manufacturers) are never executed
    directly; they become a task for human approval. Answer users in Dutch.
    TXT)]
class BackofficeServer extends Server
{
    protected array $tools = [
        BackofficeStatus::class,
        ListOpenTasks::class,
        ListJobRuns::class,
        SearchSupplierItems::class,
        SearchProducts::class,
        ListInboundMails::class,
        ReadInboundMail::class,
        ListPriceLists::class,
        ListBids::class,
        ListQuotes::class,
        ListLinkReport::class,
        ListOdooReport::class,
    ];

    protected array $resources = [
        //
    ];

    protected array $prompts = [
        //
    ];
}
