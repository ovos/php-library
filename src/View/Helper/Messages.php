<?php
declare(strict_types=1);

namespace Ovos\View\Helper;

use Ovos\Service\Disabled;
use Ovos\Service\Session;
use Ovos\View;
use Ovos\View\Helper;
use Ovos\View\Helper\Messages\Message;
use Closure;
use Countable;

use function array_is_list;
use function count;
use function is_array;
use function is_bool;
use function is_string;
use function register_shutdown_function;

/**
 * Messages
 *
 * Flash messages for the next page. The session holds each message as a
 * map of its fields (see export()), so reading it back restores no object;
 * the helper hands out Message objects.
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Messages extends Helper implements Countable
{
	public const string SESSION_NAMESPACE = 'messages';
	
	protected Session|Disabled $session;
	
	/**
	 * Internal namespace
	 */
	protected ?string $namespace;
	
	/**
	 * @var ?Message[]
	 */
	protected ?array $items = [];
	
	/**
	 * The json session handler has no by-reference storage and no
	 * request-end write-back: changes are persisted explicitly instead
	 */
	protected bool $writeThrough = false;
	
	/**
	 * Whether $items is attached to the session storage — see bind()
	 */
	protected bool $bound = false;
	
	/**
	 * The php handler's slot of the messages in $_SESSION, bound by
	 * reference; it holds their array form (see export())
	 */
	protected mixed $slot = null;
	
	public function __construct()
	{
		parent::__construct();
		
		$this->session = $this->container->get(Session::SYMBOL);
		if($this->session instanceof Session)
		{
			$this->writeThrough =
				$this->session->getHandler() === Session::HANDLER_JSON;
			
			// bind to the stored messages only when the request HAS a
			// session: a guest without one cannot have flash messages, and
			// the read would MINT a session (+ Set-Cookie, + storage entry)
			// on every page that renders this helper
			if($this->session->exists())
			{
				$this->bind();
			}
		}
	}
	
	/**
	 * Attaches $items to the session storage — the access that starts a
	 * session when none exists. Runs on construction for requests that
	 * already carry one, and otherwise lazily from the first WRITE, which
	 * is the legitimate reason to start a session for a guest.
	 */
	protected function bind(): void
	{
		if($this->writeThrough)
		{
			$this->items = $this->restore(
				$this->session->get(self::SESSION_NAMESPACE));
		}
		else
		{
			// the php handler writes $_SESSION when the request ends: the
			// messages are exported into the slot once more then, so a message
			// changed after it was added (setIsRaw(), setTitle()) is stored too;
			// a slot that a logout took out of $_SESSION stores nothing
			$this->slot = &$this->session->{self::SESSION_NAMESPACE};
			$this->items = $this->restore($this->slot);
			$this->atRequestEnd($this->persist(...));
		}
		
		$this->bound = true;
	}
	
	public function messages(
		?string $namespace = null,
	): static
	{
		$this->setNamespace($namespace);
		
		return $this;
	}
	
	public function setNamespace(
		?string $namespace,
	): static
	{
		$this->namespace = $namespace;
		
		return $this;
	}
	
	public function getNamespace(): ?string
	{
		return $this->namespace;
	}
	
	/**
	 * @return Message[]
	 */
	public function &getItems(): array
	{
		if($this->items === null)
		{
			$this->items = [];
		}
		
		if($this->namespace === null)
		{
			return $this->items;
		}
		
		if(isset($this->items[$this->namespace]) === false)
		{
			$this->items[$this->namespace] = [];
		}
		
		return $this->items[$this->namespace];
	}
	
	public function addMessage(
		?string $type = null,
		?string $description = null,
		?string $title = null,
	): Message
	{
		// a write is what makes a guest's session worth starting — bind
		// now if construction skipped it for the session-less request
		if($this->bound === false && $this->session instanceof Session)
		{
			$this->bind();
		}
		
		$message = new Message($type, $description, $title);
		$this->getItems()[] = $message;
		$this->persist();
		
		return $message;
	}
	
	public function addSuccess(
		?string $description = null,
		?string $title = null,
	): Message
	{
		return $this->addMessage(Message::TYPE_SUCCESS, 
			$description,
			$title,
		);
	}
	
	public function addInfo(
		?string $description = null,
		?string $title = null,
	): Message
	{
		return $this->addMessage(Message::TYPE_INFO,
			$description,
			$title,
		);
	}
	
	public function addError(
		?string $description = null,
		?string $title = null,
	): Message
	{
		return $this->addMessage(Message::TYPE_ERROR,
			$description,
			$title,
		);
	}
	
	public function addWarning(
		?string $description = null,
		?string $title = null,
	): Message
	{
		return $this->addMessage(Message::TYPE_WARNING,
			$description,
			$title,
		);
	}
	
	public function hasSuccess(): bool
	{
		foreach($this->getItems() as $item)
		{
			if($item->isSuccess())
			{
				return true;
			}
		}
		
		return false;
	}
	
	public function hasError(): bool
	{
		foreach($this->getItems() as $item)
		{
			if($item->isError())
			{
				return true;
			}
		}
		
		return false;
	}
	
	public function __toString(): string
	{
		if($this->count() === 0)
		{
			return '';
		}
		
		$view = new View('helpers/messages.phtml');
		$view->messages = $this->toArray();
		$view->markup = $this->usesMarkup();
		
		return $view->render();
	}
	
	public function count(): int
	{
		return count($this->getItems());
	}
	
	/**
	 * Returns messages and empties the list
	 * 
	 * @return Message[]
	 */
	public function toArray(): array
	{
		$items = $this->getItems(); // copy
		$this->items = null;
		$this->persist();
		
		return $items;
	}
	
	/**
	 * Stores the messages in their array form: into the slot under the php
	 * handler, null once there are none; written through under json, removed
	 * once there are none
	 */
	protected function persist(): void
	{
		// unbound = nothing was ever stored for this request, so there is
		// nothing to remove — and the remove() would start a session
		if($this->bound === false)
		{
			return;
		}
		
		$stored = $this->export($this->items ?? []);
		if($this->writeThrough === false)
		{
			$this->slot = $stored === [] ? null : $stored;
			
			return;
		}
		
		if($stored === [])
		{
			$this->session->remove(self::SESSION_NAMESPACE);
			
			return;
		}
		
		$this->session->set(self::SESSION_NAMESPACE, $stored);
	}
	
	/**
	 * Runs the callback when the request ends; the php handler's own write
	 * of the session comes after it
	 */
	protected function atRequestEnd(
		Closure $callback,
	): void
	{
		register_shutdown_function($callback);
	}
	
	/**
	 * The array form the session holds: a message as a map of its fields, a
	 * namespace as a list of such maps; a namespace without messages and
	 * anything that is not a message are left out
	 */
	protected function export(
		array $items,
	): array
	{
		$stored = [];
		foreach($items as $key => $entry)
		{
			if($entry instanceof Message)
			{
				$stored[$key] = $this->fields($entry);
				
				continue;
			}
			
			if(is_array($entry) === false)
			{
				continue;
			}
			
			$list = [];
			foreach($entry as $message)
			{
				if($message instanceof Message)
				{
					$list[] = $this->fields($message);
				}
			}
			
			if($list !== [])
			{
				$stored[$key] = $list;
			}
		}
		
		return $stored;
	}
	
	/**
	 * A message as the session holds it
	 */
	protected function fields(
		Message $message,
	): array
	{
		return [
			'type' => $message->getType(),
			'description' => $message->getDescription(),
			'title' => $message->getTitle(),
			'raw' => $message->isRaw(),
		];
	}
	
	/**
	 * The messages of a stored value, as Message objects, a namespace as a
	 * list of them. Whatever the session holds reads without an error: the
	 * array form, Message objects, a leaf the json handler did not restore,
	 * anything else; what is not a message is left out, the rest keeps its
	 * order.
	 */
	protected function restore(
		mixed $stored,
	): array
	{
		if(is_array($stored) === false)
		{
			return [];
		}
		
		$items = [];
		foreach($stored as $key => $entry)
		{
			$message = $this->message($entry);
			if($message !== null)
			{
				$items[] = $message;
				
				continue;
			}
			
			// a namespace: a list under its name (a numeric name is an int key)
			if(is_array($entry) === true
				&& (is_string($key) === true || array_is_list($entry) === true))
			{
				$list = $this->restoreList($entry);
				if($list !== [])
				{
					$items[$key] = $list;
				}
			}
		}
		
		return $items;
	}
	
	/**
	 * The messages of a namespace's list, in order
	 *
	 * @return Message[]
	 */
	protected function restoreList(
		array $entries,
	): array
	{
		$messages = [];
		foreach($entries as $entry)
		{
			$message = $this->message($entry);
			if($message !== null)
			{
				$messages[] = $message;
			}
		}
		
		return $messages;
	}
	
	/**
	 * One stored message: a Message object as it is, the array form as a new
	 * Message; null for anything else, so a field of the wrong type never
	 * reaches the constructor
	 */
	protected function message(
		mixed $entry,
	): ?Message
	{
		if($entry instanceof Message)
		{
			return $entry;
		}
		
		if(is_array($entry) === false
			|| is_string($entry['type'] ?? null) === false)
		{
			return null;
		}
		
		$description = $entry['description'] ?? null;
		$title = $entry['title'] ?? null;
		$raw = $entry['raw'] ?? false;
		if(($description !== null && is_string($description) === false)
			|| ($title !== null && is_string($title) === false)
			|| is_bool($raw) === false)
		{
			return null;
		}
		
		return new Message($entry['type'], $description, $title, $raw);
	}
}
